<?php

namespace App\Services;

use App\Enums\TicketPriority;
use App\Models\Inbox;
use App\Models\SlaPolicy;
use App\Models\Ticket;

class SlaService
{
    /**
     * Calculate and set the SLA deadline on a ticket.
     *
     * Policy resolution order:
     * 1. Inbox-assigned SLA policy (if active)
     * 2. Any active org-level SLA policy (fallback)
     */
    public function calculateDeadline(Ticket $ticket): void
    {
        $policy = null;

        if ($ticket->inbox_id) {
            $inbox = Inbox::withoutGlobalScopes()
                ->select(['id', 'sla_policy_id'])
                ->find($ticket->inbox_id);

            if ($inbox?->sla_policy_id) {
                $policy = SlaPolicy::withoutGlobalScopes()
                    ->where('id', $inbox->sla_policy_id)
                    ->where('is_active', true)
                    ->first();
            }
        }

        $policy ??= SlaPolicy::withoutGlobalScopes()
            ->where('organization_id', $ticket->organization_id)
            ->where('is_active', true)
            ->first();

        if (! $policy) {
            return;
        }

        $priorityValue = $ticket->priority instanceof TicketPriority
            ? $ticket->priority->value
            : (string) $ticket->priority;

        $overrides = $policy->priority_overrides ?? [];
        $resolutionHours = $overrides[$priorityValue]['resolution_time_hours']
            ?? $policy->resolution_time_hours;

        if ($resolutionHours === null) {
            return;
        }

        $deadline = ($ticket->created_at ?? now())->copy()->addHours((int) $resolutionHours);

        Ticket::withoutGlobalScopes()
            ->where('id', $ticket->id)
            ->update(['sla_deadline' => $deadline]);
    }
}
