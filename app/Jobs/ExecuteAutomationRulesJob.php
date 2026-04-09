<?php

namespace App\Jobs;

use App\Models\AutomationExecutionLog;
use App\Models\InboxAutomationRule;
use App\Models\Ticket;
use App\Services\AutomationActionExecutorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class ExecuteAutomationRulesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 60;

    public function __construct(
        public readonly string $inboxId,
        public readonly string $eventType,
        public readonly string $ticketId,
    ) {}

    public function handle(AutomationActionExecutorService $executor): void
    {
        $ticket = Ticket::withoutGlobalScopes()
            ->with(['requester', 'inbox.organization', 'assignees'])
            ->find($this->ticketId);

        if (! $ticket) {
            return;
        }

        $rules = InboxAutomationRule::where('inbox_id', $this->inboxId)
            ->where('event_type', $this->eventType)
            ->where('is_active', true)
            ->with(['actions' => fn ($q) => $q->orderBy('order_index')])
            ->get();

        if ($rules->isEmpty()) {
            return;
        }

        foreach ($rules as $rule) {
            foreach ($rule->actions as $action) {
                try {
                    $executor->execute($action, $rule, $ticket, $this->eventType);
                } catch (\Throwable $e) {
                    Log::error("Automation action {$action->id} failed: {$e->getMessage()}");

                    AutomationExecutionLog::create([
                        'ticket_id' => $this->ticketId,
                        'rule_id' => $rule->id,
                        'action_id' => $action->id,
                        'event_type' => $this->eventType,
                        'action_type' => $action->action_type,
                        'action_details' => [],
                        'status' => 'failed',
                        'error_message' => $e->getMessage(),
                        'executed_at' => now(),
                    ]);
                }
            }
        }
    }
}
