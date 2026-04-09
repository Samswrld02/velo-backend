<?php

namespace App\Jobs;

use App\Enums\TicketStatus;
use App\Models\AutomationExecutionLog;
use App\Models\InboxAutomationRule;
use App\Models\Ticket;
use App\Services\AutomationActionExecutorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class ProcessScheduledAutomationRulesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 300;

    public int $tries = 3;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 120];
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('ProcessScheduledAutomationRulesJob permanently failed', [
            'error' => $exception->getMessage(),
        ]);
    }

    public function handle(AutomationActionExecutorService $executor): void
    {
        $rules = InboxAutomationRule::withoutGlobalScopes()
            ->whereNotNull('schedule_type')
            ->where('is_active', true)
            ->with(['actions' => fn ($q) => $q->orderBy('order_index'), 'inbox'])
            ->get();

        if ($rules->isEmpty()) {
            return;
        }

        foreach ($rules as $rule) {
            $this->processRule($rule, $executor);
        }
    }

    private function processRule(InboxAutomationRule $rule, AutomationActionExecutorService $executor): void
    {
        $query = Ticket::withoutGlobalScopes()
            ->with(['requester', 'inbox.organization', 'assignees'])
            ->where('inbox_id', $rule->inbox_id)
            ->whereNotIn('status', [
                TicketStatus::Resolved->value,
                TicketStatus::Closed->value,
            ]);

        if ($rule->schedule_type === 'inactivity') {
            $query->where('updated_at', '<', now()->subHours($rule->schedule_value));
        } elseif ($rule->schedule_type === 'open_age') {
            $query->where('created_at', '<', now()->subHours($rule->schedule_value));
        } else {
            return;
        }

        $query->chunkById(100, function ($tickets) use ($rule, $executor): void {
            foreach ($tickets as $ticket) {
                // Idempotency: skip if this rule already fired successfully for this ticket
                $alreadyExecuted = AutomationExecutionLog::where('rule_id', $rule->id)
                    ->where('ticket_id', $ticket->id)
                    ->where('status', 'success')
                    ->exists();

                if ($alreadyExecuted) {
                    continue;
                }

                foreach ($rule->actions as $action) {
                    try {
                        $executor->execute($action, $rule, $ticket, $rule->schedule_type);
                    } catch (\Throwable $e) {
                        Log::error("Scheduled automation action {$action->id} failed for ticket {$ticket->id}: {$e->getMessage()}");

                        AutomationExecutionLog::create([
                            'ticket_id' => $ticket->id,
                            'rule_id' => $rule->id,
                            'action_id' => $action->id,
                            'event_type' => $rule->schedule_type,
                            'action_type' => $action->action_type,
                            'action_details' => [],
                            'status' => 'failed',
                            'error_message' => $e->getMessage(),
                            'executed_at' => now(),
                        ]);
                    }
                }
            }
        });
    }
}
