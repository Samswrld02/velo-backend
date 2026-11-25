<?php

namespace App\Jobs;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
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
            'inReplyTo',
            'inReplyTo.authorContact',
            'inReplyTo.authorUser',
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

        // Append quoted previous message for mail conversation continuity.
        // Prefer the explicitly linked parent; fall back to the most recent
        // preceding message in the thread (may be null for the first reply).
        // Internal notes are for colleagues only and must never be quoted.
        $linkedParent = $message->inReplyTo?->visibility === MessageVisibility::Public
            ? $message->inReplyTo
            : null;

        $parentMessage = $linkedParent
            ?? TicketMessage::withoutGlobalScopes()
                ->where('ticket_id', $ticket->id)
                ->where('id', '!=', $message->id)
                ->where('visibility', MessageVisibility::Public)
                ->whereNotNull('body')
                ->where('body', '!=', '')
                ->latest('created_at')
                ->first();

        if ($parentMessage && $parentMessage->body) {
            $parentDate = $parentMessage->created_at?->format('D, d M Y') ?? '';
            $parentAuthor = $parentMessage->author_type === MessageAuthorType::Contact
                ? ($parentMessage->authorContact?->name ?? $parentMessage->authorUser?->name ?? 'Onbekend')
                : ($parentMessage->authorUser?->name ?? 'Onbekend');

            $label = htmlspecialchars("Op {$parentDate} schreef {$parentAuthor}:", ENT_QUOTES | ENT_HTML5);

            $quotedHtml = <<<HTML
                <div class="velo-mail-quote" style="margin-top:1em;padding-left:1ex;border-left:2px solid #ccc">
                    <p style="color:#555;font-size:.85em;margin:0 0 .5em">{$label}</p>
                    <blockquote style="margin:0;padding:0">{$parentMessage->body}</blockquote>
                </div>
                HTML;

            $bodyHtml .= $quotedHtml;
        }

        $from = $inbox->reply_from_email ?: $inbox->email_address ?: config('mail.from.address');

        // Look up the RFC 2822 Message-ID from the most recent public message in this
        // thread for email threading (In-Reply-To / References headers)
        $inReplyTo = TicketMessage::where('ticket_id', $ticket->id)
            ->where('visibility', MessageVisibility::Public)
            ->whereNotNull('rfc_message_id')
            ->latest('created_at')
            ->value('rfc_message_id');

        $providerMessageId = null;

        try {
            if ($inbox->connection_type === 'gmail' && ! empty($inbox->gmail_credentials['connected'])) {
                $accessToken = $gmailService->refreshTokenIfNeeded($inbox);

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
                $result = $postmarkService->sendEmail($from, $contact->email, $subject, $bodyHtml, $inReplyTo);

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
