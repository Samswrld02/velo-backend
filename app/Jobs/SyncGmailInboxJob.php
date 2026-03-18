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
use App\Models\CronExecutionLog;
use App\Models\CronJob;
use App\Models\EmailBlockPattern;
use App\Models\Inbox;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TrelloEmailCommand;
use App\Services\GmailService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncGmailInboxJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(
        public readonly ?string $inboxId = null,
    ) {}

    public function handle(GmailService $gmailService): void
    {
        $cronJob = CronJob::where('function_name', 'gmail_sync')->first();
        $executionLog = null;
        $startTime = now();
        $processedCount = 0;

        if ($cronJob) {
            $executionLog = CronExecutionLog::create([
                'job_id' => $cronJob->id,
                'started_at' => $startTime,
                'status' => 'running',
            ]);
        }

        try {
            $inboxes = Inbox::withoutGlobalScopes()
                ->where('connection_type', 'gmail')
                ->where('is_active', true)
                ->when($this->inboxId, fn ($q) => $q->where('id', $this->inboxId))
                ->get();

            foreach ($inboxes as $inbox) {
                try {
                    $processedCount += $this->syncInbox($inbox, $gmailService);
                } catch (\Throwable $e) {
                    Log::error("Gmail sync mislukt voor inbox {$inbox->id}: ".$e->getMessage());
                }
            }

            if ($executionLog) {
                $executionLog->update([
                    'completed_at' => now(),
                    'status' => 'success',
                    'records_processed' => $processedCount,
                    'execution_time_ms' => now()->diffInMilliseconds($startTime),
                ]);
            }

            if ($cronJob) {
                $cronJob->update([
                    'last_run_at' => now(),
                    'next_run_at' => now()->addMinutes($cronJob->interval_minutes),
                ]);
            }
        } catch (\Throwable $e) {
            if ($executionLog) {
                $executionLog->update([
                    'completed_at' => now(),
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'execution_time_ms' => now()->diffInMilliseconds($startTime),
                ]);
            }

            throw $e;
        }
    }

    private function syncInbox(Inbox $inbox, GmailService $gmailService): int
    {
        $credentials = $inbox->gmail_credentials;

        if (! is_array($credentials) || empty($credentials['access_token'])) {
            Log::warning("Gmail sync overgeslagen voor inbox {$inbox->id}: geen credentials.");

            return 0;
        }

        $accessToken = $gmailService->refreshTokenIfNeeded($inbox);
        $afterMs = now()->subDays(7)->getTimestampMs();
        $messages = $gmailService->fetchMessages($accessToken, $afterMs);
        $processedCount = 0;

        foreach ($messages as $message) {
            try {
                if ($this->processMessage($message, $inbox, $accessToken, $gmailService)) {
                    $processedCount++;
                }
            } catch (\Throwable $e) {
                Log::error("Gmail bericht verwerking mislukt: {$message['id']}", [
                    'inbox_id' => $inbox->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Inbox::withoutGlobalScopes()->where('id', $inbox->id)->update(['last_synced_at' => now()]);
        $inbox->last_synced_at = now();

        return $processedCount;
    }

    /**
     * Process a single Gmail message: dedup, extract, create ticket/message.
     *
     * @param  array<string, mixed>  $message
     */
    private function processMessage(
        array $message,
        Inbox $inbox,
        string $accessToken,
        GmailService $gmailService,
    ): bool {
        $gmailMessageId = $message['id'];
        $threadId = $message['threadId'] ?? null;
        $labelIds = $message['labelIds'] ?? [];

        // Dedup: check if message already exists
        $existingMessage = TicketMessage::where('gmail_message_id', $gmailMessageId)->first();
        if ($existingMessage) {
            $needsUpdate = str_contains($existingMessage->body, 'cid:');
            if (! $needsUpdate) {
                return false;
            }
        }

        // Extract headers
        $headers = collect($message['payload']['headers'] ?? [])
            ->keyBy(fn (array $h): string => strtolower($h['name']));

        $fromHeader = $headers['from']['value'] ?? '';
        $subject = mb_substr($headers['subject']['value'] ?? '(geen onderwerp)', 0, 500);
        $internalDateMs = (int) ($message['internalDate'] ?? now()->getTimestampMs());
        $emailDate = Carbon::createFromTimestampMs($internalDateMs);

        // Parse "Name <email@example.com>" or just "email@example.com"
        if (preg_match('/^"?([^"<>]*)"?\s*<([^>]+)>$/', trim($fromHeader), $matches)) {
            $fromName = trim($matches[1]) ?: 'Onbekend';
            $fromEmail = strtolower(trim($matches[2]));
        } else {
            $fromEmail = strtolower(trim($fromHeader));
            $fromName = $fromEmail;
        }

        // Validate email
        if (! filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $fromName = mb_substr($fromName, 0, 100);

        // Skip SENT-only messages from inbox's own address
        $isSentOnly = in_array('SENT', $labelIds) && ! in_array('INBOX', $labelIds);
        if ($isSentOnly && strtolower($fromEmail) === strtolower($inbox->email_address)) {
            return false;
        }

        // Extract body with inline images
        $body = $gmailService->extractMessageBody($message, $accessToken);

        // If updating an existing message with resolved cid: references
        if ($existingMessage) {
            $existingMessage->update(['body' => $body]);

            return true;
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
            return false;
        }

        // Check email block patterns
        if ($this->isBlocked($inbox->organization_id, $fromEmail, $subject, $body)) {
            return false;
        }

        // Find or create ticket by gmail_thread_id
        $ticket = null;
        if ($threadId) {
            $ticket = Ticket::withoutGlobalScopes()
                ->where('gmail_thread_id', $threadId)
                ->where('inbox_id', $inbox->id)
                ->first();
        }

        $isNewTicket = $ticket === null;

        if ($isNewTicket) {
            $ticket = Ticket::create([
                'inbox_id' => $inbox->id,
                'organization_id' => $inbox->organization_id,
                'requester_id' => $contact->id,
                'subject' => $subject,
                'description' => $body,
                'status' => TicketStatus::New,
                'priority' => $contact->priority
                    ? TicketPriority::tryFrom($contact->priority) ?? TicketPriority::Normal
                    : TicketPriority::Normal,
                'channel' => TicketChannel::Email,
                'type' => TicketType::Question,
                'gmail_thread_id' => $threadId,
                'gmail_message_id' => $gmailMessageId,
            ]);

            TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'created');
        }

        // Create ticket message
        $ticketMessage = new TicketMessage([
            'ticket_id' => $ticket->id,
            'author_type' => MessageAuthorType::Contact,
            'author_id' => $contact->id,
            'body' => $body,
            'via' => 'email',
            'visibility' => MessageVisibility::Public,
            'gmail_message_id' => $gmailMessageId,
        ]);
        $ticketMessage->created_at = $emailDate;
        $ticketMessage->save();

        MessageCreated::dispatch($ticketMessage->id, $ticket->id, $inbox->organization_id);

        if (! $isNewTicket) {
            TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'updated');
        }

        // Create notification for new tickets
        if ($isNewTicket) {
            Notification::create([
                'inbox_id' => $inbox->id,
                'ticket_id' => $ticket->id,
                'type' => 'new_ticket',
                'customer_name' => $fromName,
                'subject' => $subject,
                'ticket_number' => $ticket->ticket_number,
                'is_read' => false,
            ]);
        }

        // Dispatch automation rules
        $eventType = $isNewTicket ? 'ticket_created' : 'message_added';
        ExecuteAutomationRulesJob::dispatch($inbox->id, $eventType, $ticket->id);

        // Dispatch Discord log for new tickets
        if ($inbox->discord_log_webhook_url && $isNewTicket) {
            SendDiscordLogJob::dispatch($inbox->id, $ticket->id, 'ticket_created');
        }

        // Process Trello email commands
        $this->processTrelloCommands($contact, $ticket, $inbox, $subject, $body);

        return true;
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

    /**
     * Process Trello email commands for a contact if any trigger patterns match.
     */
    private function processTrelloCommands(
        Contact $contact,
        Ticket $ticket,
        Inbox $inbox,
        string $subject,
        string $body,
    ): void {
        $commands = TrelloEmailCommand::withoutGlobalScopes()
            ->where('contact_id', $contact->id)
            ->where('is_active', true)
            ->get();

        if ($commands->isEmpty()) {
            return;
        }

        $org = Organization::withoutGlobalScopes()->find($inbox->organization_id);
        $trelloToken = $org?->trello_api_token;
        $trelloKey = config('services.trello.key');

        if (! $trelloToken || ! $trelloKey) {
            return;
        }

        $triggerText = $subject."\n".strip_tags($body);

        foreach ($commands as $command) {
            if (! str_contains($triggerText, $command->trigger_pattern)) {
                continue;
            }

            $this->createTrelloCard($command, $ticket, $subject, $body, $trelloKey, $trelloToken);
        }
    }

    private function createTrelloCard(
        TrelloEmailCommand $command,
        Ticket $ticket,
        string $subject,
        string $body,
        string $trelloKey,
        string $trelloToken,
    ): void {
        try {
            $vars = [
                '{subject}' => $subject,
                '{ticket_number}' => (string) $ticket->ticket_number,
                '{body}' => mb_substr(strip_tags($body), 0, 100),
            ];

            $cardTitle = mb_substr(strtr($command->card_title_template ?? $subject, $vars), 0, 500);
            $cardDesc = mb_substr(strtr($command->card_description_template ?? '', $vars), 0, 16000);

            Http::post('https://api.trello.com/1/cards', [
                'key' => $trelloKey,
                'token' => $trelloToken,
                'idList' => $command->trello_list_id,
                'name' => $cardTitle,
                'desc' => $cardDesc,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Trello kaart aanmaken mislukt voor ticket {$ticket->id}: ".$e->getMessage());
        }
    }
}
