<?php

namespace App\Jobs;

use App\Models\EmailTemplate;
use App\Models\TicketMessage;
use App\Services\GmailService;
use App\Services\PostmarkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendTicketReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly string $messageId,
        public readonly string $organizationId,
    ) {}

    public function handle(GmailService $gmailService, PostmarkService $postmarkService): void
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
                $subject = $this->substituteVariables($template->subject, $variables);
                $bodyHtml = $this->substituteVariables($template->body_html, $variables);
            }
        }

        $from = $inbox->reply_from_email ?: $inbox->email_address ?: 'noreply@example.com';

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

            $gmailService->sendEmail(
                $accessToken,
                $from,
                $contact->email,
                $subject,
                $bodyHtml,
                $ticket->gmail_thread_id,
                $inReplyTo,
            );
        } else {
            $postmarkService->sendEmail($from, $contact->email, $subject, $bodyHtml);
        }

        SendDiscordLogJob::dispatch($inbox->id, $ticket->id, 'reply_sent', [
            'recipientEmail' => $contact->email,
            'recipientName' => $contact->name,
        ]);
    }

    /**
     * Replace {variable} placeholders in a template string.
     *
     * @param  array<string, string>  $variables
     */
    private function substituteVariables(string $template, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $template = str_replace('{'.$key.'}', $value, $template);
        }

        return $template;
    }
}
