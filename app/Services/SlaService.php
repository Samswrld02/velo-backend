<?php

namespace App\Services;

use App\Enums\TicketPriority;
use App\Models\Inbox;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use Carbon\Carbon;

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
        $responseHours = $overrides[$priorityValue]['response_time_hours']
            ?? $policy->response_time_hours;

        $baseTime = ($ticket->created_at ?? now())->copy();
        $updates = [];

        if ($resolutionHours !== null) {
            $updates['sla_deadline'] = $this->resolveDeadline($baseTime, (int) $resolutionHours, $policy);
        }

        if ($responseHours !== null) {
            $updates['first_response_sla_deadline'] = $this->resolveDeadline($baseTime, (int) $responseHours, $policy);
        }

        if (empty($updates)) {
            return;
        }

        Ticket::withoutGlobalScopes()
            ->where('id', $ticket->id)
            ->update($updates);
    }

    /**
     * Resolve a deadline using business hours when configured, otherwise wall-clock.
     */
    private function resolveDeadline(Carbon $baseTime, int $hours, SlaPolicy $policy): Carbon
    {
        if ($this->hasBusinessHours($policy)) {
            return $this->addBusinessHours($baseTime->copy(), $hours, $policy);
        }

        return $baseTime->copy()->addHours($hours);
    }

    /**
     * Check whether a policy has business hours configured.
     */
    private function hasBusinessHours(SlaPolicy $policy): bool
    {
        return $policy->business_hours_start !== null
            && $policy->business_hours_end !== null
            && is_array($policy->working_days)
            && count($policy->working_days) > 0;
    }

    /**
     * Add hours counting only business-hours time on working days.
     */
    private function addBusinessHours(Carbon $current, int $hours, SlaPolicy $policy): Carbon
    {
        if ($hours <= 0) {
            return $current;
        }

        $workingDays = $policy->working_days;

        [$bhStartHour, $bhStartMinute] = array_map('intval', explode(':', $policy->business_hours_start));
        [$bhEndHour, $bhEndMinute] = array_map('intval', explode(':', $policy->business_hours_end));

        $bhStartMinutes = $bhStartHour * 60 + $bhStartMinute;
        $bhEndMinutes = $bhEndHour * 60 + $bhEndMinute;

        $remaining = $hours * 60; // work in minutes for precision

        // Move current to the next valid business moment
        $current = $this->moveToNextBusinessMoment($current, $workingDays, $bhStartMinutes, $bhEndMinutes);

        $maxIterations = $hours * 10 + 10;
        $iterations = 0;

        while ($remaining > 0 && $iterations < $maxIterations) {
            $iterations++;
            $currentMinuteOfDay = $current->hour * 60 + $current->minute;
            $minutesLeftToday = $bhEndMinutes - $currentMinuteOfDay;

            if ($minutesLeftToday <= 0) {
                $current = $this->advanceToNextWorkingDay($current, $workingDays, $bhStartMinutes);

                continue;
            }

            if ($remaining <= $minutesLeftToday) {
                $current->addMinutes($remaining);
                $remaining = 0;
            } else {
                $remaining -= $minutesLeftToday;
                $current = $this->advanceToNextWorkingDay($current, $workingDays, $bhStartMinutes);
            }
        }

        return $current;
    }

    /**
     * Move a timestamp to the next valid business moment.
     *
     * @param  list<int>  $workingDays
     */
    private function moveToNextBusinessMoment(Carbon $current, array $workingDays, int $bhStartMinutes, int $bhEndMinutes): Carbon
    {
        $currentMinuteOfDay = $current->hour * 60 + $current->minute;

        if (! in_array($current->dayOfWeekIso, $workingDays)) {
            return $this->advanceToNextWorkingDay($current, $workingDays, $bhStartMinutes);
        }

        if ($currentMinuteOfDay < $bhStartMinutes) {
            return $current->setTime((int) floor($bhStartMinutes / 60), $bhStartMinutes % 60, 0);
        }

        if ($currentMinuteOfDay >= $bhEndMinutes) {
            return $this->advanceToNextWorkingDay($current, $workingDays, $bhStartMinutes);
        }

        return $current;
    }

    /**
     * Advance to the start of business hours on the next working day.
     *
     * @param  list<int>  $workingDays
     */
    private function advanceToNextWorkingDay(Carbon $current, array $workingDays, int $bhStartMinutes): Carbon
    {
        $current->addDay()->setTime((int) floor($bhStartMinutes / 60), $bhStartMinutes % 60, 0);

        // Advance until we hit a working day (max 7 iterations)
        $safety = 0;
        while (! in_array($current->dayOfWeekIso, $workingDays) && $safety < 7) {
            $current->addDay();
            $safety++;
        }

        return $current;
    }
}
