<?php

namespace App\Jobs;

use App\Enums\TicketStatus;
use App\Events\TicketUpdated;
use App\Models\Notification;
use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class CheckSlaDeadlinesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 300;

    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 60];
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('CheckSlaDeadlinesJob permanently failed', [
            'error' => $exception->getMessage(),
        ]);
    }

    public function handle(): void
    {
        Ticket::withoutGlobalScopes()
            ->with('requester')
            ->where('sla_deadline', '<', now())
            ->where('sla_breached', false)
            ->whereNotIn('status', [
                TicketStatus::Resolved->value,
                TicketStatus::Closed->value,
                TicketStatus::WaitingForCustomer->value,
            ])
            ->chunkById(100, function ($tickets): void {
                foreach ($tickets as $ticket) {
                    Ticket::withoutGlobalScopes()
                        ->where('id', $ticket->id)
                        ->update(['sla_breached' => true]);

                    Notification::create([
                        'inbox_id' => $ticket->inbox_id,
                        'ticket_id' => $ticket->id,
                        'type' => 'sla_breached',
                        'customer_name' => $ticket->requester?->name ?? '',
                        'subject' => $ticket->subject,
                        'ticket_number' => $ticket->ticket_number,
                    ]);

                    TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');
                }
            });

        // Phase 2: SLA warning notifications (30 minutes before breach)
        Ticket::withoutGlobalScopes()
            ->with('requester')
            ->where('sla_deadline', '>', now())
            ->where('sla_deadline', '<=', now()->addMinutes(30))
            ->where('sla_breached', false)
            ->whereNull('sla_warning_sent_at')
            ->whereNotIn('status', [
                TicketStatus::Resolved->value,
                TicketStatus::Closed->value,
                TicketStatus::WaitingForCustomer->value,
            ])
            ->chunkById(100, function ($tickets): void {
                foreach ($tickets as $ticket) {
                    Notification::create([
                        'inbox_id' => $ticket->inbox_id,
                        'ticket_id' => $ticket->id,
                        'type' => 'sla_warning',
                        'customer_name' => $ticket->requester?->name ?? '',
                        'subject' => $ticket->subject,
                        'ticket_number' => $ticket->ticket_number,
                    ]);

                    SendSlaWarningEmailJob::dispatch($ticket->id);

                    Ticket::withoutGlobalScopes()
                        ->where('id', $ticket->id)
                        ->update(['sla_warning_sent_at' => now()]);
                }
            });

        // Phase 3: First-response SLA breach detection
        Ticket::withoutGlobalScopes()
            ->with('requester')
            ->where('first_response_sla_deadline', '<', now())
            ->where('first_response_sla_breached', false)
            ->whereNull('first_response_at')
            ->whereNotIn('status', [
                TicketStatus::Resolved->value,
                TicketStatus::Closed->value,
                TicketStatus::WaitingForCustomer->value,
            ])
            ->chunkById(100, function ($tickets): void {
                foreach ($tickets as $ticket) {
                    Ticket::withoutGlobalScopes()
                        ->where('id', $ticket->id)
                        ->update(['first_response_sla_breached' => true]);

                    Notification::create([
                        'inbox_id' => $ticket->inbox_id,
                        'ticket_id' => $ticket->id,
                        'type' => 'sla_first_response_breached',
                        'customer_name' => $ticket->requester?->name ?? '',
                        'subject' => $ticket->subject,
                        'ticket_number' => $ticket->ticket_number,
                    ]);

                    TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');
                }
            });
    }
}
