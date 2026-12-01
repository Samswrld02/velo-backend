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
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TrelloEmailCommand;
use App\Services\EmailBlockPatternService;
use App\Services\GmailRateLimitedException;
use App\Services\GmailService;
use App\Services\SlaService;
use App\Services\TrelloService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @property string $connection
 * @property string $queue
 */
class SyncGmailInboxJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * How often a message that fails to process is tried before it is given up.
     */
    private const MAX_MESSAGE_ATTEMPTS = 3;

    public $timeout = 3600;

    public $tries = 1;

    public function __construct(
        public readonly ?string $inboxId = null,
    ) {
        $this->connection = 'database-gmail';
        $this->queue = 'gmail';
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('gmail')->critical('SyncGmailInboxJob permanently failed', [
            'inbox_id' => $this->inboxId,
            'error' => $exception->getMessage(),
        ]);
    }

    public function handle(GmailService $gmailService, EmailBlockPatternService $blockPatternService, SlaService $slaService): void
    {
        $inboxes = Inbox::withoutGlobalScopes()
            ->where('connection_type', 'gmail')
            ->where('is_active', true)
            ->when($this->inboxId, fn ($q) => $q->where('id', $this->inboxId))
            ->get();

        Log::channel('gmail')->info('SyncGmailInboxJob gestart', [
            'inbox_id' => $this->inboxId,
            'inbox_count' => $inboxes->count(),
        ]);

        foreach ($inboxes as $inbox) {
            if ($this->isRateLimited($inbox)) {
                continue;
            }

            try {
                $count = $this->syncInbox($inbox, $gmailService, $blockPatternService, $slaService);
                Log::channel('gmail')->info("Inbox {$inbox->id} ({$inbox->email_address}) sync voltooid", [
                    'processed' => $count,
                ]);
            } catch (GmailRateLimitedException $e) {
                $this->pauseUntil($inbox, $e->retryAfter);
            } catch (\Throwable $e) {
                Log::channel('gmail')->error("Gmail sync mislukt voor inbox {$inbox->id}", [
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * A backfill only needs the full message when it isn't stored yet, or when its
     * stored body still has unresolved cid: images that a refetch can fill in.
     */
    private function isNotImportedYet(string $gmailMessageId): bool
    {
        return ! TicketMessage::query()
            ->where('gmail_message_id', $gmailMessageId)
            ->where('body', 'not like', '%cid:%')
            ->exists();
    }

    private function isRateLimited(Inbox $inbox): bool
    {
        $rateLimitedUntil = $inbox->gmail_credentials['rate_limited_until'] ?? null;

        return $rateLimitedUntil !== null && Carbon::parse($rateLimitedUntil)->isFuture();
    }

    /**
     * Remember Gmail's "Retry after" so the next runs leave this inbox alone:
     * every call during the block would push the retry time further out.
     */
    private function pauseUntil(Inbox $inbox, CarbonInterface $retryAfter): void
    {
        $inbox->refresh();

        $credentials = $inbox->gmail_credentials;
        $credentials['rate_limited_until'] = $retryAfter->toIso8601String();
        $inbox->gmail_credentials = $credentials;
        $inbox->saveQuietly();

        Log::channel('gmail')->error("Gmail rate limit voor inbox {$inbox->id}, gepauzeerd tot {$retryAfter->toIso8601String()}");
    }

    private function syncInbox(Inbox $inbox, GmailService $gmailService, EmailBlockPatternService $blockPatternService, SlaService $slaService): int
    {
        $credentials = $inbox->gmail_credentials;

        if (! is_array($credentials) || empty($credentials['access_token'])) {
            Log::channel('gmail')->warning("Gmail sync overgeslagen voor inbox {$inbox->id}: geen credentials.");

            return 0;
        }

        $accessToken = $gmailService->refreshTokenIfNeeded($inbox);

        // Re-read credentials after token refresh (refresh may have updated them)
        $credentials = $inbox->gmail_credentials;
        $storedHistoryId = $credentials['history_id'] ?? null;

        $messages = [];
        $newHistoryId = null;
        $usedIncremental = false;

        if ($storedHistoryId) {
            // Attempt incremental sync via History API
            $historyResult = $gmailService->fetchHistory($accessToken, $storedHistoryId);

            if ($historyResult !== null) {
                $usedIncremental = true;
                $newHistoryId = $historyResult['historyId'];

                // Fetch full message details for each changed message
                foreach ($historyResult['messageIds'] as $messageId) {
                    $fullMessage = $gmailService->fetchFullMessage($accessToken, $messageId);
                    if ($fullMessage) {
                        $messages[] = $fullMessage;
                    }
                }
            } else {
                Log::channel('gmail')->info("Gmail history verlopen voor inbox {$inbox->id}, terugvallen op volledige backfill.");
            }
        }

        $processedCount = 0;
        $failedMessageIds = [];

        if (! $usedIncremental) {
            // Full 7-day backfill (initial sync or expired historyId). Each page is
            // processed as soon as it is fetched, so a 429 or timeout halfway keeps
            // the earlier pages and the next run skips them.
            Log::channel('gmail')->info("Inbox {$inbox->id}: volledige backfill gestart (7 dagen)");
            $afterMs = now()->subDays(7)->getTimestampMs();
            $result = $gmailService->fetchMessages(
                $accessToken,
                $afterMs,
                $this->isNotImportedYet(...),
                function (array $pageMessages) use (&$processedCount, &$failedMessageIds, $inbox, $accessToken, $gmailService, $blockPatternService, $slaService): void {
                    $processedCount += $this->processMessages($pageMessages, $inbox, $accessToken, $gmailService, $blockPatternService, $slaService, $failedMessageIds);
                },
            );
            $processedCount += $this->processMessages($result['messages'], $inbox, $accessToken, $gmailService, $blockPatternService, $slaService, $failedMessageIds);
            $newHistoryId = $result['historyId'];
        } else {
            Log::channel('gmail')->info("Inbox {$inbox->id}: incrementeel sync, ".count($messages).' berichten opgehaald');
            $processedCount = $this->processMessages($messages, $inbox, $accessToken, $gmailService, $blockPatternService, $slaService, $failedMessageIds);
        }

        $retryMessageIds = $this->retryFailedMessages($inbox, $accessToken, $gmailService, $blockPatternService, $slaService, $processedCount);

        foreach ($failedMessageIds as $failedMessageId) {
            $retryMessageIds[$failedMessageId] ??= 1;
        }

        // history_id always moves forward, so the next run is incremental instead of
        // another backfill; failed messages are retried by id instead.
        // Use Eloquent save() so the encrypted:array cast encrypts gmail_credentials properly.
        $inbox->last_synced_at = now();
        $freshCredentials = $inbox->gmail_credentials;
        unset($freshCredentials['rate_limited_until'], $freshCredentials['retry_message_ids']);
        if ($newHistoryId) {
            $freshCredentials['history_id'] = $newHistoryId;
        }
        if ($retryMessageIds !== []) {
            $freshCredentials['retry_message_ids'] = $retryMessageIds;
        }
        $inbox->gmail_credentials = $freshCredentials;

        $inbox->saveQuietly();

        return $processedCount;
    }

    /**
     * Try the messages that failed in earlier runs once more. A message that keeps
     * failing is given up after MAX_MESSAGE_ATTEMPTS, so it can't be retried forever.
     *
     * @return array<string, int> message id => attempts so far, for the messages still to retry
     *
     * @throws GmailRateLimitedException
     */
    private function retryFailedMessages(
        Inbox $inbox,
        string $accessToken,
        GmailService $gmailService,
        EmailBlockPatternService $blockPatternService,
        SlaService $slaService,
        int &$processedCount,
    ): array {
        $stillFailing = [];

        foreach ($inbox->gmail_credentials['retry_message_ids'] ?? [] as $messageId => $attempts) {
            $messageId = (string) $messageId;
            $failed = [];
            $message = $gmailService->fetchFullMessage($accessToken, $messageId);

            if ($message === null) {
                $failed[] = $messageId;
            } else {
                $processedCount += $this->processMessages([$message], $inbox, $accessToken, $gmailService, $blockPatternService, $slaService, $failed);
            }

            if ($failed === []) {
                continue;
            }

            if ($attempts + 1 >= self::MAX_MESSAGE_ATTEMPTS) {
                Log::channel('gmail')->error('Gmail bericht opgegeven na '.self::MAX_MESSAGE_ATTEMPTS.' pogingen', [
                    'message_id' => $messageId,
                    'inbox_id' => $inbox->id,
                ]);

                continue;
            }

            $stillFailing[$messageId] = $attempts + 1;
        }

        return $stillFailing;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, string>  $failedMessageIds  Gmail id of each message that failed, appended to
     *
     * @throws GmailRateLimitedException
     */
    private function processMessages(
        array $messages,
        Inbox $inbox,
        string $accessToken,
        GmailService $gmailService,
        EmailBlockPatternService $blockPatternService,
        SlaService $slaService,
        array &$failedMessageIds,
    ): int {
        $processedCount = 0;

        foreach ($messages as $message) {
            try {
                if ($this->processMessage($message, $inbox, $accessToken, $gmailService, $blockPatternService, $slaService)) {
                    $processedCount++;
                }
            } catch (GmailRateLimitedException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $summary = $this->extractMessageSummary($message);
                Log::channel('gmail')->error('Gmail bericht verwerking mislukt', [
                    'message_id' => $message['id'],
                    'inbox_id' => $inbox->id,
                    'subject' => $summary['subject'],
                    'from' => $summary['from'],
                    'error' => $e->getMessage(),
                ]);

                $failedMessageIds[] = $message['id'];
            }
        }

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
        EmailBlockPatternService $blockPatternService,
        SlaService $slaService,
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

        $rfcMessageId = $headers['message-id']['value'] ?? null;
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
        if ($blockPatternService->isBlocked($inbox->organization_id, $fromEmail, $subject, $body)) {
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

        if (! $isNewTicket) {
            $body = $gmailService->stripQuotedThread($body);
        }

        if ($isNewTicket) {
            $ticket = DB::transaction(fn (): Ticket => Ticket::create([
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
            ]));

            TicketUpdated::dispatch($ticket->id, $inbox->organization_id, 'created');

            $slaService->calculateDeadline($ticket);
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
            'rfc_message_id' => $rfcMessageId,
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

        // Log activity (observer dispatches Discord)
        ActivityLog::create([
            'organization_id' => $inbox->organization_id,
            'inbox_id' => $inbox->id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => $isNewTicket ? 'ticket_created' : 'customer_replied',
            'actor_name' => $contact->name,
            'actor_id' => null,
            'details' => $isNewTicket ? [] : ['senderName' => $contact->name],
        ]);

        // Process Trello email commands
        $this->processTrelloCommands($contact, $ticket, $inbox, $subject, $body);

        Log::channel('gmail')->debug('Bericht verwerkt', [
            'message_id' => $gmailMessageId,
            'inbox_id' => $inbox->id,
            'subject' => $subject,
            'from' => $fromEmail,
            'new_ticket' => $isNewTicket,
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{subject: string, from: string}
     */
    private function extractMessageSummary(array $message): array
    {
        $headers = collect($message['payload']['headers'] ?? [])
            ->keyBy(fn (array $h): string => strtolower($h['name']));

        return [
            'subject' => mb_substr($headers['subject']['value'] ?? '(geen onderwerp)', 0, 200),
            'from' => $headers['from']['value'] ?? '(onbekend)',
        ];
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

            $cardTitle = strtr($command->card_title_template ?? $subject, $vars);
            $cardDesc = strtr($command->card_description_template ?? '', $vars);

            app(TrelloService::class)->createCard($trelloToken, $command->trello_list_id, $cardTitle, $cardDesc);
        } catch (\Throwable $e) {
            Log::channel('gmail')->warning("Trello kaart aanmaken mislukt voor ticket {$ticket->id}: ".$e->getMessage());
        }
    }
}
