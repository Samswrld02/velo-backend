<?php

namespace App\Services;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketUpdated;
use App\Models\AutomationExecutionLog;
use App\Models\EmailTemplate;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use App\Models\Ticket;

class AutomationActionExecutorService
{
    public function __construct(
        private PostmarkService $postmarkService,
        private TemplateVariableService $templateService,
    ) {}

    public function execute(
        InboxAutomationAction $action,
        InboxAutomationRule $rule,
        Ticket $ticket,
        string $eventOrScheduleType,
    ): void {
        match ($action->action_type) {
            'send_email' => $this->executeSendEmail($action, $rule, $ticket, $eventOrScheduleType),
            'change_status' => $this->executeChangeStatus($action, $rule, $ticket, $eventOrScheduleType),
            'change_priority' => $this->executeChangePriority($action, $rule, $ticket, $eventOrScheduleType),
            default => null,
        };
    }

    private function executeSendEmail(
        InboxAutomationAction $action,
        InboxAutomationRule $rule,
        Ticket $ticket,
        string $eventOrScheduleType,
    ): void {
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
                $subject = $this->templateService->substitute($template->subject ?? '', $variables);
                $htmlBody = $this->templateService->substitute($template->body_html ?? '', $variables);
            }
        }

        if (empty($subject)) {
            $subject = $config['subject'] ?? "Ticket #{$ticket->ticket_number} - {$ticket->subject}";
            $subject = $this->templateService->substitute($subject, $variables);
        }

        if (empty($htmlBody)) {
            $htmlBody = $this->templateService->substitute($config['body'] ?? '', $variables);
        }

        $to = $config['to_email'] ?? $ticket->requester?->email ?? '';
        $from = $config['from_email'] ?? $ticket->inbox?->email_address ?? 'noreply@example.com';

        if (empty($to)) {
            throw new \RuntimeException('Geen ontvanger e-mailadres beschikbaar.');
        }

        $result = $this->postmarkService->sendEmail($from, $to, $subject, $htmlBody);

        AutomationExecutionLog::create([
            'ticket_id' => $ticket->id,
            'rule_id' => $rule->id,
            'action_id' => $action->id,
            'event_type' => $eventOrScheduleType,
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

    private function executeChangeStatus(
        InboxAutomationAction $action,
        InboxAutomationRule $rule,
        Ticket $ticket,
        string $eventOrScheduleType,
    ): void {
        $config = $action->action_config ?? [];
        $newStatus = $config['status'] ?? null;

        if (! $newStatus || ! TicketStatus::tryFrom($newStatus)) {
            throw new \RuntimeException("Ongeldige status: {$newStatus}");
        }

        $updateData = ['status' => $newStatus];

        if (in_array($newStatus, [TicketStatus::Closed->value, TicketStatus::Resolved->value])) {
            $timestampField = $newStatus === TicketStatus::Closed->value ? 'closed_at' : 'resolved_at';
            $updateData[$timestampField] = now();
        }

        Ticket::withoutGlobalScopes()
            ->where('id', $ticket->id)
            ->update($updateData);

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');

        AutomationExecutionLog::create([
            'ticket_id' => $ticket->id,
            'rule_id' => $rule->id,
            'action_id' => $action->id,
            'event_type' => $eventOrScheduleType,
            'action_type' => $action->action_type,
            'action_details' => [
                'status' => $newStatus,
                'previous_status' => $ticket->status->value,
            ],
            'status' => 'success',
            'error_message' => null,
            'executed_at' => now(),
        ]);
    }

    private function executeChangePriority(
        InboxAutomationAction $action,
        InboxAutomationRule $rule,
        Ticket $ticket,
        string $eventOrScheduleType,
    ): void {
        $config = $action->action_config ?? [];
        $newPriority = $config['priority'] ?? null;

        if (! $newPriority || ! TicketPriority::tryFrom($newPriority)) {
            throw new \RuntimeException("Ongeldige prioriteit: {$newPriority}");
        }

        Ticket::withoutGlobalScopes()
            ->where('id', $ticket->id)
            ->update(['priority' => $newPriority]);

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');

        AutomationExecutionLog::create([
            'ticket_id' => $ticket->id,
            'rule_id' => $rule->id,
            'action_id' => $action->id,
            'event_type' => $eventOrScheduleType,
            'action_type' => $action->action_type,
            'action_details' => [
                'priority' => $newPriority,
                'previous_priority' => $ticket->priority->value,
            ],
            'status' => 'success',
            'error_message' => null,
            'executed_at' => now(),
        ]);
    }
}
