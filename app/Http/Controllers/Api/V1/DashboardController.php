<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * GET /dashboard/stats — KPI counts, response time, resolution time, weekly count.
     */
    public function stats(): JsonResponse
    {
        $orgId = app('current_organization_id');

        $statusCounts = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $avgResponseHours = $this->computeAvgHours($orgId, 'first_response_at');
        $avgResolutionHours = $this->computeAvgHours($orgId, 'resolved_at');

        $thisWeekCount = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->whereBetween('created_at', [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ])->count();

        $slaBreachedCount = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->where('sla_breached', true)
            ->count();

        $slaBreachingSoonCount = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->where('sla_breached', false)
            ->whereNotNull('sla_deadline')
            ->where('sla_deadline', '>', now())
            ->where('sla_deadline', '<=', now()->addHours(2))
            ->whereNotIn('status', ['resolved', 'closed'])
            ->count();

        $ticketsWithSla = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->whereNotNull('sla_deadline')
            ->count();

        $orgSlaBreachedCount = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->where('sla_breached', true)
            ->count();

        $slaComplianceRate = $ticketsWithSla > 0
            ? round(($ticketsWithSla - $orgSlaBreachedCount) / $ticketsWithSla * 100, 1)
            : null;

        $slaProjectedComplianceRate = $ticketsWithSla > 0
            ? round(($ticketsWithSla - $orgSlaBreachedCount - $slaBreachingSoonCount) / $ticketsWithSla * 100, 1)
            : null;

        return response()->json([
            'new_count' => (int) ($statusCounts['new'] ?? 0),
            'in_progress_count' => (int) ($statusCounts['in_progress'] ?? 0),
            'resolved_count' => (int) ($statusCounts['resolved'] ?? 0),
            'closed_count' => (int) ($statusCounts['closed'] ?? 0),
            'avg_response_time_hours' => $avgResponseHours,
            'avg_resolution_time_hours' => $avgResolutionHours,
            'this_week_count' => $thisWeekCount,
            'sla_breached_count' => $slaBreachedCount,
            'sla_breaching_soon_count' => $slaBreachingSoonCount,
            'sla_compliance_rate' => $slaComplianceRate,
            'sla_projected_compliance_rate' => $slaProjectedComplianceRate,
        ]);
    }

    /**
     * GET /dashboard/trend — 14-day ticket creation vs resolution trend.
     */
    public function trend(): JsonResponse
    {
        $orgId = app('current_organization_id');
        $startDate = now()->subDays(13)->startOfDay();

        $createdCounts = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->where('created_at', '>=', $startDate)
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('COUNT(*) as count'))
            ->groupBy('date')
            ->pluck('count', 'date');

        $resolvedCounts = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $startDate)
            ->select(DB::raw('DATE(resolved_at) as date'), DB::raw('COUNT(*) as count'))
            ->groupBy('date')
            ->pluck('count', 'date');

        $trend = [];
        for ($i = 0; $i < 14; $i++) {
            $date = now()->subDays(13 - $i)->toDateString();
            $trend[] = [
                'date' => $date,
                'created' => (int) ($createdCounts[$date] ?? 0),
                'resolved' => (int) ($resolvedCounts[$date] ?? 0),
            ];
        }

        return response()->json($trend);
    }

    /**
     * GET /dashboard/agent-stats — Per-agent assignment and resolution metrics.
     */
    public function agentStats(): JsonResponse
    {
        $orgId = app('current_organization_id');

        $diffExpr = $this->secondsDiffExpression('tickets.created_at', 'tickets.first_response_at');

        $agents = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->join('users', 'ticket_assignees.user_id', '=', 'users.id')
            ->where('tickets.organization_id', $orgId)
            ->select(
                'users.id as agent_id',
                'users.name as agent_name',
                DB::raw('COUNT(DISTINCT ticket_assignees.ticket_id) as assigned_count'),
                DB::raw("SUM(CASE WHEN tickets.status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolved_count"),
                DB::raw("AVG(CASE WHEN tickets.first_response_at IS NOT NULL THEN {$diffExpr} ELSE NULL END) as avg_response_time_seconds"),
            )
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('assigned_count')
            ->get();

        $result = $agents->map(fn ($agent) => [
            'agent_id' => $agent->agent_id,
            'agent_name' => $agent->agent_name,
            'assigned_count' => (int) $agent->assigned_count,
            'resolved_count' => (int) $agent->resolved_count,
            'avg_response_time_hours' => $agent->avg_response_time_seconds !== null
                ? round($agent->avg_response_time_seconds / 3600, 1)
                : null,
        ]);

        return response()->json($result->values());
    }

    /**
     * GET /dashboard/my-stats — Personal metrics for the authenticated agent.
     */
    public function myStats(): JsonResponse
    {
        $orgId = app('current_organization_id');
        $userId = auth()->id();

        $diffExpr = $this->secondsDiffExpression('tickets.created_at', 'tickets.first_response_at');

        $totals = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->where('tickets.organization_id', $orgId)
            ->where('ticket_assignees.user_id', $userId)
            ->whereNotNull('ticket_assignees.assigned_at')
            ->select(
                DB::raw('COUNT(DISTINCT ticket_assignees.ticket_id) as assigned_count'),
                DB::raw("SUM(CASE WHEN tickets.status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolved_count"),
                DB::raw("AVG(CASE WHEN tickets.first_response_at IS NOT NULL THEN {$diffExpr} ELSE NULL END) as avg_response_time_seconds"),
            )
            ->first();

        $startOfWeek = now()->startOfWeek();
        $endOfWeek = now()->endOfWeek();

        $assignedThisWeek = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->where('tickets.organization_id', $orgId)
            ->where('ticket_assignees.user_id', $userId)
            ->whereNotNull('ticket_assignees.assigned_at')
            ->whereBetween('ticket_assignees.assigned_at', [$startOfWeek, $endOfWeek])
            ->count(DB::raw('DISTINCT ticket_assignees.ticket_id'));

        $resolvedThisWeek = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->where('tickets.organization_id', $orgId)
            ->where('ticket_assignees.user_id', $userId)
            ->whereNotNull('tickets.resolved_at')
            ->whereBetween('tickets.resolved_at', [$startOfWeek, $endOfWeek])
            ->count(DB::raw('DISTINCT ticket_assignees.ticket_id'));

        $dailyAssigned = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->where('tickets.organization_id', $orgId)
            ->where('ticket_assignees.user_id', $userId)
            ->whereNotNull('ticket_assignees.assigned_at')
            ->where('ticket_assignees.assigned_at', '>=', $startOfWeek)
            ->select(
                DB::raw('DATE(ticket_assignees.assigned_at) as date'),
                DB::raw('COUNT(DISTINCT ticket_assignees.ticket_id) as count'),
            )
            ->groupBy('date')
            ->pluck('count', 'date');

        $dailyResolved = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->where('tickets.organization_id', $orgId)
            ->where('ticket_assignees.user_id', $userId)
            ->whereNotNull('tickets.resolved_at')
            ->where('tickets.resolved_at', '>=', $startOfWeek)
            ->select(
                DB::raw('DATE(tickets.resolved_at) as date'),
                DB::raw('COUNT(DISTINCT ticket_assignees.ticket_id) as count'),
            )
            ->groupBy('date')
            ->pluck('count', 'date');

        $trend = [];
        for ($i = 0; $i < 7; $i++) {
            $date = $startOfWeek->copy()->addDays($i)->toDateString();
            $trend[] = [
                'date' => $date,
                'assigned' => (int) ($dailyAssigned[$date] ?? 0),
                'resolved' => (int) ($dailyResolved[$date] ?? 0),
            ];
        }

        $assignedCount = (int) $totals->assigned_count;
        $resolvedCount = (int) $totals->resolved_count;

        return response()->json([
            'assigned_count' => $assignedCount,
            'resolved_count' => $resolvedCount,
            'assigned_this_week' => $assignedThisWeek,
            'resolved_this_week' => $resolvedThisWeek,
            'resolution_rate' => $assignedCount > 0
                ? round($resolvedCount / $assignedCount * 100, 1)
                : null,
            'avg_response_time_hours' => $totals->avg_response_time_seconds !== null
                ? round($totals->avg_response_time_seconds / 3600, 1)
                : null,
            'weekly_trend' => $trend,
        ]);
    }

    /**
     * GET /dashboard/activity-feed — Last 30 activity_log entries for the current org.
     */
    public function activityFeed(): JsonResponse
    {
        $orgId = app('current_organization_id');

        $activities = ActivityLog::where('organization_id', $orgId)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        $result = $activities->map(fn (ActivityLog $activity) => [
            'id' => $activity->id,
            'event_type' => $activity->event_type,
            'actor_name' => $activity->actor_name,
            'actor_id' => $activity->actor_id,
            'ticket_id' => $activity->ticket_id,
            'ticket_number' => $activity->ticket_number,
            'ticket_subject' => $activity->ticket_subject,
            'details' => $activity->details,
            'created_at' => $activity->created_at->toISOString(),
        ]);

        return response()->json($result);
    }

    /**
     * Compute the average hours between created_at and the given timestamp column
     * using a single SQL aggregate (O(1) memory regardless of row count).
     */
    private function computeAvgHours(string $orgId, string $column): ?float
    {
        if (! in_array($column, ['first_response_at', 'resolved_at'], true)) {
            throw new \InvalidArgumentException("Invalid column: {$column}");
        }

        $diffExpr = $this->secondsDiffExpression('created_at', $column);

        $avgSeconds = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->whereNotNull($column)
            ->avg(DB::raw($diffExpr));

        return $avgSeconds !== null
            ? round($avgSeconds / 3600, 1)
            : null;
    }

    /**
     * Return a SQL expression that computes the difference in seconds between two columns.
     * Uses TIMESTAMPDIFF for MySQL and strftime for SQLite (used in tests).
     */
    private function secondsDiffExpression(string $fromColumn, string $toColumn): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "(strftime('%s', {$toColumn}) - strftime('%s', {$fromColumn}))";
        }

        return "TIMESTAMPDIFF(SECOND, {$fromColumn}, {$toColumn})";
    }
}
