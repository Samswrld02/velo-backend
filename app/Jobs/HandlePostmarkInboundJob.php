<?php

namespace App\Jobs;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Events\MessageCreated;
use App\Events\TicketUpdated;
use App\Models\Contact;
use App\Models\EmailBlockPattern;
use App\Models\Inbox;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class HandlePostmarkInboundJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly array $payload,
    ) {}

    public function handle(): void
    {
        $fromEmail = $this->extractEmail($this->payload['From'] ?? '');
        $fromName = mb_substr($this->payload['FromName'] ?? $fromEmail, 0, 100);
        $recipientEmail = $this->payload['OriginalRecipient']
            ?? $this->extractEmail($this->payload['To'] ?? '');

        $fromEmail = strtolower(trim($fromEmail));
        $recipientEmail = strtolower(trim($recipientEmail));

        if (! filter_var($fromEmail, FILTER_VALIDATE_EMAIL)
            || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            Log::warning("Postmark inbound overgeslagen: ongeldig e-mailadres. From: {$fromEmail}, To: {$recipientEmail}");

            return;
        }

        // Find inbox by recipient email
        $inbox = Inbox::withoutGlobalScopes()
            ->where('email_address', $recipientEmail)
            ->where('is_active', true)
            ->first();

        if (! $inbox) {
            Log::warning("Onbekend postvak voor e-mail: {$recipientEmail}");

            return;
        }

        // Extract message fields
        $subject = mb_substr($this->payload['Subject'] ?? '(geen onderwerp)', 0, 500);
        $postmarkMessageId = $this->payload['MessageID'] ?? null;
        $emailDate = ! empty($this->payload['Date'])
            ? Carbon::parse($this->payload['Date'])
            : now();

        $htmlBody = $this->payload['HtmlBody'] ?? null;
        $textBody = $this->payload['TextBody'] ?? null;
        $body = $htmlBody ?: ($textBody ? nl2br(e($textBody)) : '');

        // Dedup by Postmark MessageID
        if ($postmarkMessageId
            && TicketMessage::where('gmail_message_id', $postmarkMessageId)->exists()) {
            return;
        }

        // Get or create contact
        $contact = Contact::withoutGlobalScopes()
            ->where('email', $fromEmail)
            ->where('organization_id', $inbox->organization_id)
            ->first();

        if (! $contact) {
            $contact = Contact::create([
                'email' => $fromEmail,
                'name' => $fromName,
                'organization_id' => $inbox->organization_id,
            ]);
        }

        // Skip flagged contacts
        if ($contact->is_flagged) {
            return;
        }

        // Check email block patterns
        if ($this->isBlocked($inbox->organization_id, $fromEmail, $subject, $body)) {
            return;
        }

        // Thread detection: match [Ticket #XXXX] in subject
        $existingTicket = null;
        if (preg_match('/\[Ticket #(\d+)\]/i', $subject, $matches)) {
            $existingTicket = Ticket::withoutGlobalScopes()
                ->where('ticket_number', (int) $matches[1])
                ->where('organization_id', $inbox->organization_id)
                ->first();
        }

        if ($existingTicket) {
            $this->addMessageToExistingTicket($existingTicket, $contact, $inbox, $body, $postmarkMessageId, $emailDate);
        } else {
            $this->createNewTicket($inbox, $contact, $subject, $body, $postmarkMessageId, $emailDate, $fromName);
        }
    }

    private function addMessageToExistingTicket(
        Ticket $ticket,
        Contact $contact,
        Inbox $inbox,
        string $body,
        ?string $postmarkMessageId,
        Carbon $emailDate,
    ): void {
        $message = new TicketMessage([
            'ticket_id' => $ticket->id,
            'author_type' => MessageAuthorType::Contact,
            'author_id' => $contact->id,
            'visibility' => MessageVisibility::Public,
            'body' => $body,
            'via' => 'email',
            'gmail_message_id' => $postmarkMessageId,
        ]);
        $message->created_at = $emailDate;
        $message->save();

        MessageCreated::dispatch($message->id, $ticket->id, $inbox->organization_id);

        // Reopen closed tickets
        if ($ticket->status === TicketStatus::Closed) {
            Ticket::withoutGlobalScopes()
                ->where('id', $ticket->id)
                ->update(['status' => TicketStatus::New->value, 'closed_at' => null]);
        }

        TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'updated');

        ExecuteAutomationRulesJob::dispatch($inbox->id, 'message_added', $ticket->id);
    }

    private function createNewTicket(
        Inbox $inbox,
        Contact $contact,
        string $subject,
        string $body,
        ?string $postmarkMessageId,
        Carbon $emailDate,
        string $fromName,
    ): void {
        // Strip Re:/Fwd:/FW:/AW:/Antw: prefixes
        $cleanSubject = trim(preg_replace('/^(Re:|Fwd:|FW:|AW:|Antw:)\s*/i', '', $subject));
        $cleanSubject = mb_substr($cleanSubject ?: '(geen onderwerp)', 0, 500);

        $ticket = Ticket::create([
            'inbox_id' => $inbox->id,
            'organization_id' => $inbox->organization_id,
            'requester_id' => $contact->id,
            'subject' => $cleanSubject,
            'description' => $body,
            'status' => TicketStatus::New,
            'priority' => $contact->priority
                ? TicketPriority::tryFrom($contact->priority) ?? TicketPriority::Normal
                : TicketPriority::Normal,
            'type' => TicketType::Question,
            'channel' => TicketChannel::Email,
        ]);

        TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'created');

        $message = new TicketMessage([
            'ticket_id' => $ticket->id,
            'author_type' => MessageAuthorType::Contact,
            'author_id' => $contact->id,
            'visibility' => MessageVisibility::Public,
            'body' => $body,
            'via' => 'email',
            'gmail_message_id' => $postmarkMessageId,
        ]);
        $message->created_at = $emailDate;
        $message->save();

        MessageCreated::dispatch($message->id, $ticket->id, $inbox->organization_id);

        Notification::create([
            'inbox_id' => $inbox->id,
            'ticket_id' => $ticket->id,
            'type' => 'new_ticket',
            'customer_name' => $fromName,
            'subject' => $cleanSubject,
            'ticket_number' => $ticket->ticket_number,
            'is_read' => false,
        ]);

        ExecuteAutomationRulesJob::dispatch($inbox->id, 'ticket_created', $ticket->id);

        if ($inbox->discord_log_webhook_url) {
            SendDiscordLogJob::dispatch($inbox->id, $ticket->id, 'ticket_created');
        }
    }

    /**
     * Extract a bare email address from a "Name <email>" formatted string.
     */
    private function extractEmail(string $input): string
    {
        if (preg_match('/<([^>]+)>/', $input, $matches)) {
            return $matches[1];
        }

        return trim($input);
    }

    /**
     * Check if the email should be blocked by any active block pattern.
     */
    private function isBlocked(string $organizationId, string $fromEmail, string $subject, string $body): bool
    {
        $patterns = EmailBlockPattern::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get();

        if ($patterns->isEmpty()) {
            return false;
        }

        $textToCheck = mb_strtolower($fromEmail."\n".$subject."\n".strip_tags($body));

        return $patterns->contains(function (EmailBlockPattern $pattern) use ($textToCheck, $fromEmail, $subject, $body): bool {
            $lowerPattern = mb_strtolower($pattern->pattern);

            return match ($pattern->match_type) {
                'contains' => str_contains($textToCheck, $lowerPattern),
                'starts_with' => str_starts_with($textToCheck, $lowerPattern),
                'exact' => $textToCheck === $lowerPattern,
                'regex' => (bool) @preg_match('/'.str_replace('/', '\/', $pattern->pattern).'/i', $fromEmail."\n".$subject."\n".$body),
                default => false,
            };
        });
    }
}
