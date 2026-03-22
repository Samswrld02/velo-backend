<?php

namespace App\Jobs;

use App\Enums\TicketStatus;
use App\Events\TicketUpdated;
use App\Models\CronExecutionLog;
use App\Models\CronJob;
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

    public int $tries = 1;

    public function handle(): void
    {
        $cronJob = CronJob::where('function_name', 'check_sla_deadlines')->first();
        $executionLog = null;
        $startTime = now();
        $processed = 0;

        if ($cronJob) {
            $executionLog = CronExecutionLog::create([
                'job_id' => $cronJob->id,
                'started_at' => $startTime,
                'status' => 'running',
            ]);
        }

        try {
            Ticket::withoutGlobalScopes()
                ->with('requester')
                ->where('sla_deadline', '<', now())
                ->where('sla_breached', false)
                ->whereNotIn('status', [
                    TicketStatus::Resolved->value,
                    TicketStatus::Closed->value,
                ])
                ->chunkById(100, function ($tickets) use (&$processed): void {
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

                        $processed++;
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
                ])
                ->chunkById(100, function ($tickets) use (&$processed): void {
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

                        $processed++;
                    }
                });

            if ($executionLog) {
                $executionLog->update([
                    'completed_at' => now(),
                    'status' => 'success',
                    'records_processed' => $processed,
                    'execution_time_ms' => now()->diffInMilliseconds($startTime),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('CheckSlaDeadlinesJob failed: '.$e->getMessage());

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

        if ($cronJob) {
            $cronJob->update([
                'last_run_at' => now(),
                'next_run_at' => now()->addMinutes(15),
            ]);
        }
    }
}
