<?php

namespace App\Jobs;

use App\Enums\TicketStatus;
use App\Models\InboxUser;
use App\Models\Ticket;
use App\Services\PostmarkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class SendSlaWarningEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public readonly string $ticketId,
    ) {}

    public function handle(PostmarkService $postmarkService): void
    {
        $ticket = Ticket::withoutGlobalScopes()
            ->with('requester')
            ->find($this->ticketId);

        if (! $ticket || ! $ticket->sla_deadline) {
            return;
        }

        if ($ticket->sla_breached) {
            return;
        }

        if (in_array($ticket->status, [TicketStatus::Resolved, TicketStatus::Closed])) {
            return;
        }

        $inbox = $ticket->inbox()->withoutGlobalScopes()->first();
        if (! $inbox) {
            return;
        }

        $minutesRemaining = (int) now()->diffInMinutes($ticket->sla_deadline, absolute: true);
        $from = $inbox->reply_from_email ?? $inbox->email_address ?? 'noreply@example.com';

        InboxUser::where('inbox_id', $ticket->inbox_id)
            ->with('user')
            ->get()
            ->each(function (InboxUser $inboxUser) use ($ticket, $from, $minutesRemaining, $postmarkService): void {
                $user = $inboxUser->user;
                if (! $user || ! $user->email) {
                    return;
                }

                try {
                    $postmarkService->sendEmail(
                        from: $from,
                        to: $user->email,
                        subject: "SLA dreigt te verlopen: #{$ticket->ticket_number} - {$ticket->subject}",
                        htmlBody: $this->buildEmailBody($ticket, $minutesRemaining, $user->name),
                    );
                } catch (\RuntimeException $e) {
                    Log::warning("SLA warning email failed for ticket {$ticket->ticket_number} to {$user->email}: {$e->getMessage()}");
                }
            });
    }

    private function buildEmailBody(Ticket $ticket, int $minutesRemaining, string $recipientName): string
    {
        $frontendUrl = config('app.frontend_url', 'http://localhost:5173');
        $ticketUrl = "{$frontendUrl}/tickets/{$ticket->id}";
        $deadline = $ticket->sla_deadline->format('d-m-Y H:i');
        $customerName = $ticket->requester?->name ?? 'Onbekend';

        return <<<HTML
        <p>Hallo {$recipientName},</p>
        <p>De SLA-deadline voor ticket <strong>#{$ticket->ticket_number}</strong> verloopt over <strong>{$minutesRemaining} minuten</strong> (om {$deadline}).</p>
        <p><strong>Onderwerp:</strong> {$ticket->subject}<br>
        <strong>Klant:</strong> {$customerName}</p>
        <p><a href="{$ticketUrl}">Open ticket</a></p>
        <p>Dit is een automatische melding van het Velo Helpdesk systeem.</p>
        HTML;
    }
}
