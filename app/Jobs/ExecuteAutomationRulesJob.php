<?php

namespace App\Jobs;

use App\Models\AutomationExecutionLog;
use App\Models\EmailTemplate;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use App\Models\Ticket;
use App\Services\PostmarkService;
use App\Services\TemplateVariableService;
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

    public function handle(PostmarkService $postmarkService, TemplateVariableService $templateService): void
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
            $actions = $rule->actions;

            foreach ($actions as $action) {
                try {
                    $this->executeAction($action, $rule, $ticket, $postmarkService, $templateService);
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

    private function executeAction(
        InboxAutomationAction $action,
        InboxAutomationRule $rule,
        Ticket $ticket,
        PostmarkService $postmarkService,
        TemplateVariableService $templateService,
    ): void {
        if ($action->action_type !== 'send_email') {
            return;
        }

        $assignee = $ticket->assignees->first();
        $variables = [
            'ticket_number' => (string) $ticket->ticket_number,
            'subject' => $ticket->subject ?? '',
            'requester_name' => $ticket->requester?->name ?? '',
            'requester_email' => $ticket->requester?->email ?? '',
            'inbox_name' => $ticket->inbox?->name ?? '',
            'assignee_name' => $assignee?->name ?? 'Niet toegewezen',
            'organization_name' => $ticket->inbox?->organization?->name ?? '',
        ];

        $config = $action->action_config ?? [];
        $subject = '';
        $htmlBody = '';

        if ($action->template_id) {
            $template = EmailTemplate::withoutGlobalScopes()->find($action->template_id);

            if ($template) {
                $subject = $templateService->substitute($template->subject ?? '', $variables);
                $htmlBody = $templateService->substitute($template->body_html ?? '', $variables);
            }
        }

        if (empty($subject)) {
            $subject = $config['subject'] ?? "Ticket #{$ticket->ticket_number} - {$ticket->subject}";
            $subject = $templateService->substitute($subject, $variables);
        }

        if (empty($htmlBody)) {
            $htmlBody = $templateService->substitute($config['body'] ?? '', $variables);
        }

        $to = $config['to_email'] ?? $ticket->requester?->email ?? '';
        $from = $config['from_email'] ?? $ticket->inbox?->email_address ?? 'noreply@example.com';

        if (empty($to)) {
            throw new \RuntimeException('Geen ontvanger e-mailadres beschikbaar.');
        }

        $result = $postmarkService->sendEmail($from, $to, $subject, $htmlBody);

        AutomationExecutionLog::create([
            'ticket_id' => $this->ticketId,
            'rule_id' => $rule->id,
            'action_id' => $action->id,
            'event_type' => $this->eventType,
            'action_type' => $action->action_type,
            'action_details' => [
                'from' => $from,
                'to' => $to,
                'subject' => $subject,
                'message_id' => $result['MessageID'] ?? null,
            ],
            'status' => 'success',
            'error_message' => null,
            'executed_at' => now(),
        ]);
    }
}
