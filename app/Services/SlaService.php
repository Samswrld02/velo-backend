<?php

namespace App\Services;

use App\Enums\TicketPriority;
use App\Models\SlaPolicy;
use App\Models\Ticket;

class SlaService
{
    /**
     * Calculate and set the SLA deadline on a ticket based on the organization's active policy.
     */
    public function calculateDeadline(Ticket $ticket): void
    {
        $policy = SlaPolicy::withoutGlobalScopes()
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
