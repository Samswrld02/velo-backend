<?php

namespace App\Jobs;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Models\EmailTemplate;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\GmailService;
use App\Services\PostmarkService;
use App\Services\TemplateVariableService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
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

    /**
     * Keeps a long thread's quote well under Gmail's message size limit.
     */
    private const MAX_QUOTED_MESSAGES = 25;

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

        $sendsViaGmail = $inbox->connection_type === 'gmail' && ! empty($inbox->gmail_credentials['connected']);

        if ($ticket->created_by !== null) {
            $subject = $this->buildStartedConversationSubject($message, $subject, $sendsViaGmail);
        }

        $bodyHtml .= $this->buildQuotedThread($message, $gmailService);

        $from = $inbox->reply_from_email ?: $inbox->email_address ?: config('mail.from.address');

        // Look up the RFC 2822 Message-ID from the most recent public message in this
        // thread for email threading (In-Reply-To / References headers)
        $inReplyTo = TicketMessage::where('ticket_id', $ticket->id)
            ->where('visibility', MessageVisibility::Public)
            ->whereNotNull('rfc_message_id')
            ->latest('created_at')
            ->value('rfc_message_id');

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

        $providerMessageId = null;

        try {
            if ($sendsViaGmail) {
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

        if ($sendsViaGmail && $ticket->created_by !== null) {
            $this->rememberGmailConversation($message, $result, $accessToken, $gmailService);
        }
    }

    /**
     * Link an agent created ticket to the Gmail conversation it started, so the
     * customer's answer is synced into this ticket instead of a new one. The email
     * is already sent here, so a failed Message-ID lookup must not fail the job.
     *
     * @param  array<string, mixed>  $sentEmail
     */
    private function rememberGmailConversation(TicketMessage $message, array $sentEmail, string $accessToken, GmailService $gmailService): void
    {
        if (! empty($sentEmail['threadId'])) {
            Ticket::withoutGlobalScopes()
                ->where('id', $message->ticket_id)
                ->whereNull('gmail_thread_id')
                ->update(['gmail_thread_id' => $sentEmail['threadId']]);
        }

        if (empty($sentEmail['id'])) {
            return;
        }

        try {
            $message->update([
                'rfc_message_id' => $gmailService->fetchMessageIdHeader($accessToken, $sentEmail['id']),
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Message-ID van verzonden ticketmail ophalen mislukt', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * An agent who creates a ticket starts the email conversation: the first email
     * carries exactly the ticket subject, later ones are a reply to it. Postmark
     * links customer replies by the [Ticket #n] marker, so a marker from the
     * organization's template is kept there.
     */
    private function buildStartedConversationSubject(TicketMessage $message, string $defaultSubject, bool $sendsViaGmail): string
    {
        $ticket = $message->ticket;

        $hasEarlierEmail = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('id', '!=', $message->id)
            ->where('visibility', MessageVisibility::Public)
            ->whereNotNull('gmail_message_id')
            ->exists();

        $subject = $hasEarlierEmail ? "Re: {$ticket->subject}" : $ticket->subject;

        if (! $sendsViaGmail && preg_match('/\[Ticket #\d+\]/i', $defaultSubject, $marker)) {
            $subject .= " {$marker[0]}";
        }

        return $subject;
    }

    /**
     * Quote the earlier public conversation under the reply, newest first, so the
     * customer can read back to the start of the ticket. When the reply is linked to
     * a specific message, the thread is quoted up to and including that message.
     * Internal notes are for colleagues only and are never quoted.
     */
    private function buildQuotedThread(TicketMessage $message, GmailService $gmailService): string
    {
        $linkedParent = $message->inReplyTo?->visibility === MessageVisibility::Public
            ? $message->inReplyTo
            : null;

        $quotedMessages = TicketMessage::withoutGlobalScopes()
            ->with(['authorContact', 'authorUser'])
            ->where('ticket_id', $message->ticket_id)
            ->where('id', '!=', $message->id)
            ->where('visibility', MessageVisibility::Public)
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->where('created_at', '<=', $linkedParent?->created_at ?? $message->created_at)
            ->latest('created_at')
            ->limit(self::MAX_QUOTED_MESSAGES)
            ->get();

        if ($quotedMessages->isEmpty()) {
            return '';
        }

        $firstMessageId = TicketMessage::withoutGlobalScopes()
            ->where('ticket_id', $message->ticket_id)
            ->oldest('created_at')
            ->value('id');

        $quotedEntries = $quotedMessages->map(function (TicketMessage $quoted) use ($firstMessageId, $gmailService): string {
            $date = $quoted->created_at?->format('D, d M Y') ?? '';
            $author = $quoted->author_type === MessageAuthorType::Contact
                ? ($quoted->authorContact?->name ?? $quoted->authorUser?->name ?? 'Onbekend')
                : ($quoted->authorUser?->name ?? 'Onbekend');
            $label = htmlspecialchars("Op {$date} schreef {$author}:", ENT_QUOTES | ENT_HTML5);

            $body = $quoted->author_type === MessageAuthorType::Contact && $quoted->id !== $firstMessageId
                ? $gmailService->stripQuotedThread($quoted->body)
                : $quoted->body;

            return <<<HTML
                <div style="margin:0 0 1em">
                    <p style="color:#555;font-size:.85em;margin:0 0 .5em">{$label}</p>
                    <blockquote style="margin:0;padding:0">{$body}</blockquote>
                </div>
                HTML;
        })->implode('');

        return <<<HTML
            <div class="velo-mail-quote" style="margin-top:1em;padding-left:1ex;border-left:2px solid #ccc">{$quotedEntries}</div>
            HTML;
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
