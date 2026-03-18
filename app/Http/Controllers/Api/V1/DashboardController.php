<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Ticket;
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

        $thisWeekCount = Ticket::whereBetween('created_at', [
            now()->startOfWeek(),
            now()->endOfWeek(),
        ])->count();

        $slaBreachedCount = Ticket::where('sla_breached', true)->count();

        return response()->json([
            'new_count' => (int) ($statusCounts['new'] ?? 0),
            'in_progress_count' => (int) ($statusCounts['in_progress'] ?? 0),
            'resolved_count' => (int) ($statusCounts['resolved'] ?? 0),
            'closed_count' => (int) ($statusCounts['closed'] ?? 0),
            'avg_response_time_hours' => $avgResponseHours,
            'avg_resolution_time_hours' => $avgResolutionHours,
            'this_week_count' => $thisWeekCount,
            'sla_breached_count' => $slaBreachedCount,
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

        // Aggregate counts via SQL (database-agnostic)
        $agents = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->join('users', 'ticket_assignees.user_id', '=', 'users.id')
            ->where('tickets.organization_id', $orgId)
            ->select(
                'users.id as agent_id',
                'users.name as agent_name',
                DB::raw('COUNT(DISTINCT ticket_assignees.ticket_id) as assigned_count'),
                DB::raw("SUM(CASE WHEN tickets.status IN ('resolved', 'closed') THEN 1 ELSE 0 END) as resolved_count"),
            )
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('assigned_count')
            ->get();

        // Compute avg response time per agent in PHP (avoids MySQL-specific TIMESTAMPDIFF)
        $responseRows = DB::table('ticket_assignees')
            ->join('tickets', 'ticket_assignees.ticket_id', '=', 'tickets.id')
            ->where('tickets.organization_id', $orgId)
            ->whereNotNull('tickets.first_response_at')
            ->select('ticket_assignees.user_id', 'tickets.created_at', 'tickets.first_response_at')
            ->get();

        $agentResponseTimes = [];
        foreach ($responseRows as $row) {
            $seconds = abs(strtotime($row->first_response_at) - strtotime($row->created_at));
            $agentResponseTimes[$row->user_id][] = $seconds;
        }

        $result = $agents->map(function ($agent) use ($agentResponseTimes) {
            $times = $agentResponseTimes[$agent->agent_id] ?? [];
            $avgHours = count($times) > 0
                ? round(array_sum($times) / count($times) / 3600, 1)
                : null;

            return [
                'agent_id' => $agent->agent_id,
                'agent_name' => $agent->agent_name,
                'assigned_count' => (int) $agent->assigned_count,
                'resolved_count' => (int) $agent->resolved_count,
                'avg_response_time_hours' => $avgHours,
            ];
        });

        return response()->json($result->values());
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
            'ticket_id' => $activity->ticket_id,
            'ticket_number' => $activity->ticket_number,
            'ticket_subject' => $activity->ticket_subject,
            'details' => $activity->details,
            'created_at' => $activity->created_at->toISOString(),
        ]);

        return response()->json($result);
    }

    /**
     * Compute the average hours between created_at and the given timestamp column.
     * Uses PHP-level computation to avoid database-specific functions (TIMESTAMPDIFF).
     */
    private function computeAvgHours(string $orgId, string $column): ?float
    {
        $tickets = DB::table('tickets')
            ->where('organization_id', $orgId)
            ->whereNotNull($column)
            ->select('created_at', $column)
            ->get();

        if ($tickets->isEmpty()) {
            return null;
        }

        $totalSeconds = 0;
        foreach ($tickets as $ticket) {
            $totalSeconds += abs(strtotime($ticket->$column) - strtotime($ticket->created_at));
        }

        return round($totalSeconds / $tickets->count() / 3600, 1);
    }
}
