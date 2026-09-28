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
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\EmailBlockPatternService;
use App\Services\SlaService;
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

    public function failed(\Throwable $exception): void
    {
        Log::critical('HandlePostmarkInboundJob permanently failed', [
            'from' => $this->payload['From'] ?? 'unknown',
            'to' => $this->payload['OriginalRecipient'] ?? $this->payload['To'] ?? 'unknown',
            'subject' => $this->payload['Subject'] ?? 'unknown',
            'message_id' => $this->payload['MessageID'] ?? null,
            'error' => $exception->getMessage(),
        ]);
    }

    public function handle(EmailBlockPatternService $blockPatternService, SlaService $slaService): void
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

        // Extract RFC 2822 Message-ID from Postmark's Headers array (case-insensitive)
        $postmarkHeaders = collect($this->payload['Headers'] ?? [])
            ->keyBy(fn (array $h): string => strtolower($h['Name']));
        $rfcMessageId = $postmarkHeaders->get('message-id')['Value'] ?? null;
        $emailDate = ! empty($this->payload['Date'])
            ? Carbon::parse($this->payload['Date'])
            : now();

        $htmlBody = $this->payload['HtmlBody'] ?? null;
        $textBody = $this->payload['TextBody'] ?? null;
        $body = $htmlBody ?: ($textBody ? nl2br(e($textBody)) : '');

        // Guard: truncate oversized bodies to 5 MB to prevent DB/memory issues
        $maxBodyBytes = 5 * 1024 * 1024;
        if (strlen($body) > $maxBodyBytes) {
            Log::warning('HandlePostmarkInboundJob: truncating oversized body', [
                'original_size' => strlen($body),
                'from' => $fromEmail,
                'message_id' => $postmarkMessageId,
            ]);
            $body = mb_strcut($body, 0, $maxBodyBytes);
        }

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
        if ($blockPatternService->isBlocked($inbox->organization_id, $fromEmail, $subject, $body)) {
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

        // Fallback: thread via In-Reply-To header (RFC 2822)
        if ($existingTicket === null) {
            $inReplyTo = $postmarkHeaders->get('in-reply-to')['Value'] ?? null;
            if ($inReplyTo !== null) {
                $parentMessage = TicketMessage::withoutGlobalScopes()
                    ->where('rfc_message_id', $inReplyTo)
                    ->whereHas('ticket', fn ($q) => $q->withoutGlobalScopes()
                        ->where('organization_id', $inbox->organization_id))
                    ->first();
                if ($parentMessage !== null) {
                    $existingTicket = Ticket::withoutGlobalScopes()
                        ->where('id', $parentMessage->ticket_id)
                        ->first();
                }
            }
        }

        if ($existingTicket) {
            $this->addMessageToExistingTicket($existingTicket, $contact, $inbox, $body, $postmarkMessageId, $emailDate, $slaService, $rfcMessageId);
        } else {
            $this->createNewTicket($inbox, $contact, $subject, $body, $postmarkMessageId, $emailDate, $fromName, $slaService, $rfcMessageId);
        }
    }

    private function addMessageToExistingTicket(
        Ticket $ticket,
        Contact $contact,
        Inbox $inbox,
        string $body,
        ?string $postmarkMessageId,
        Carbon $emailDate,
        SlaService $slaService,
        ?string $rfcMessageId = null,
    ): void {
        $message = new TicketMessage([
            'ticket_id' => $ticket->id,
            'author_type' => MessageAuthorType::Contact,
            'author_id' => $contact->id,
            'visibility' => MessageVisibility::Public,
            'body' => $body,
            'via' => 'email',
            'gmail_message_id' => $postmarkMessageId,
            'rfc_message_id' => $rfcMessageId,
        ]);
        $message->created_at = $emailDate;
        $message->save();

        MessageCreated::dispatch($message->id, $ticket->id, $inbox->organization_id);

        // Reopen closed or resolved tickets
        if (in_array($ticket->status, [TicketStatus::Closed, TicketStatus::Resolved])) {
            $oldStatusLabel = $ticket->status === TicketStatus::Closed ? 'Gesloten' : 'Opgelost';

            Ticket::withoutGlobalScopes()
                ->where('id', $ticket->id)
                ->update([
                    'status' => TicketStatus::New->value,
                    'closed_at' => null,
                    'resolved_at' => null,
                    'sla_breached' => false,
                    'sla_warning_sent_at' => null,
                ]);

            $slaService->calculateDeadline($ticket);

            ActivityLog::create([
                'organization_id' => $inbox->organization_id,
                'inbox_id' => $inbox->id,
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'ticket_subject' => $ticket->subject,
                'event_type' => 'status_changed',
                'actor_name' => $contact->name,
                'actor_id' => null,
                'details' => [
                    'old_value' => $oldStatusLabel,
                    'new_value' => 'Nieuw',
                ],
            ]);
        }

        TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'updated');

        ExecuteAutomationRulesJob::dispatch($inbox->id, 'message_added', $ticket->id);

        ActivityLog::create([
            'organization_id' => $inbox->organization_id,
            'inbox_id' => $inbox->id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'customer_replied',
            'actor_name' => $contact->name,
            'actor_id' => null,
            'details' => ['senderName' => $contact->name],
        ]);
    }

    private function createNewTicket(
        Inbox $inbox,
        Contact $contact,
        string $subject,
        string $body,
        ?string $postmarkMessageId,
        Carbon $emailDate,
        string $fromName,
        SlaService $slaService,
        ?string $rfcMessageId = null,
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

        ActivityLog::create([
            'organization_id' => $inbox->organization_id,
            'inbox_id' => $inbox->id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $cleanSubject,
            'event_type' => 'ticket_created',
            'actor_name' => $contact->name,
            'actor_id' => null,
            'details' => [],
        ]);

        TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'created');

        $slaService->calculateDeadline($ticket);

        $message = new TicketMessage([
            'ticket_id' => $ticket->id,
            'author_type' => MessageAuthorType::Contact,
            'author_id' => $contact->id,
            'visibility' => MessageVisibility::Public,
            'body' => $body,
            'via' => 'email',
            'gmail_message_id' => $postmarkMessageId,
            'rfc_message_id' => $rfcMessageId,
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
}
