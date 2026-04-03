<?php

namespace App\Jobs;

use App\Models\EmailTemplate;
use App\Models\TicketMessage;
use App\Services\GmailService;
use App\Services\PostmarkService;
use App\Services\TemplateVariableService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendTicketReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    /** @var int[] */
    public array $backoff = [30, 60];

    public function __construct(
        public readonly string $messageId,
        public readonly string $organizationId,
    ) {}

    public function handle(GmailService $gmailService, PostmarkService $postmarkService, TemplateVariableService $templateService): void
    {
        $message = TicketMessage::with([
            'ticket.inbox',
            'ticket.organization',
            'ticket.requester',
            'ticket.assignee',
        ])->find($this->messageId);

        if (! $message) {
            return;
        }

        $ticket = $message->ticket;
        $inbox = $ticket->inbox;
        $organization = $ticket->organization;
        $contact = $ticket->requester;

        if (! $contact?->email) {
            return;
        }

        // Atomic check-and-mark: prevent duplicate sends on job retry
        $shouldProceed = DB::transaction(function () use ($message): bool {
            /** @var TicketMessage|null $locked */
            $locked = TicketMessage::query()
                ->where('id', $message->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return false;
            }

            if ($locked->gmail_message_id !== null || $locked->send_attempted_at !== null) {
                return false;
            }

            $locked->update(['send_attempted_at' => now()]);

            return true;
        });

        if (! $shouldProceed) {
            return;
        }

        $variables = [
            'ticket_number' => '#'.$ticket->ticket_number,
            'subject' => $ticket->subject ?? '',
            'requester_name' => $contact->name ?? '',
            'requester_email' => $contact->email,
            'inbox_name' => $inbox->name ?? '',
            'assignee_name' => $ticket->assignee?->name ?? 'Niet toegewezen',
            'organization_name' => $organization->name ?? '',
            'reaction' => $message->body,
        ];

        $subject = "Re: Ticket {$variables['ticket_number']} - {$ticket->subject}";
        $bodyHtml = $message->body;

        if ($organization->default_email_template_id) {
            $template = EmailTemplate::withoutGlobalScopes()
                ->find($organization->default_email_template_id);

            if ($template) {
                $subject = $templateService->substitute($template->subject, $variables);
                $bodyHtml = $templateService->substitute($template->body_html, $variables);
            }
        }

        $from = $inbox->reply_from_email ?: $inbox->email_address ?: config('mail.from.address');

        $providerMessageId = null;

        try {
            if ($inbox->connection_type === 'gmail' && ! empty($inbox->gmail_credentials['connected'])) {
                $accessToken = $gmailService->refreshTokenIfNeeded($inbox);

                $inReplyTo = null;
                $lastGmailMessage = TicketMessage::where('ticket_id', $ticket->id)
                    ->whereNotNull('gmail_message_id')
                    ->latest('created_at')
                    ->first();

                if ($lastGmailMessage?->gmail_message_id) {
                    $inReplyTo = $gmailService->fetchMessageIdHeader(
                        $accessToken,
                        $lastGmailMessage->gmail_message_id,
                    );
                }

                $result = $gmailService->sendEmail(
                    $accessToken,
                    $from,
                    $contact->email,
                    $subject,
                    $bodyHtml,
                    $ticket->gmail_thread_id,
                    $inReplyTo,
                );

                $providerMessageId = $result['id'] ?? null;
            } else {
                $result = $postmarkService->sendEmail($from, $contact->email, $subject, $bodyHtml);

                $providerMessageId = $result['MessageID'] ?? null;
            }
        } catch (\Throwable $e) {
            // Reset sentinel so the next retry can call the provider again.
            // Use query builder because $message's in-memory state is stale
            // (send_attempted_at was set on a different model instance in the transaction).
            TicketMessage::query()
                ->where('id', $message->id)
                ->update(['send_attempted_at' => null]);

            throw $e;
        }

        // Write back provider message ID outside the try/catch. If this update
        // fails after a successful send, the sentinel remains set, preventing
        // duplicate delivery on retry.
        $message->update(['gmail_message_id' => $providerMessageId]);

        SendDiscordLogJob::dispatch($inbox->id, $ticket->id, 'reply_sent', [
            'recipientEmail' => $contact->email,
            'recipientName' => $contact->name,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('SendTicketReplyJob definitief mislukt', [
            'message_id' => $this->messageId,
            'organization_id' => $this->organizationId,
            'error' => $exception->getMessage(),
        ]);
    }
}
