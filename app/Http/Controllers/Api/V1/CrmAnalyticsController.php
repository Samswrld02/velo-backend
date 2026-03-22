<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CrmDeal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CrmAnalyticsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', CrmDeal::class);

        $orgId = app('current_organization_id');
        $pipelineId = $request->query('pipeline_id');

        $funnel = $this->fetchFunnel($orgId, $pipelineId);
        $velocity = $this->fetchVelocity($orgId, $pipelineId);
        $byOwner = $this->fetchByOwner($orgId, $pipelineId);

        $pipelines = [];
        foreach ($funnel as $pId => $pipeline) {
            $pipeline['velocity'] = $velocity[$pId] ?? [
                'won_count' => 0,
                'lost_count' => 0,
                'open_count' => 0,
                'win_rate' => null,
                'avg_days_to_close' => null,
            ];
            $pipelines[] = $pipeline;
        }

        return response()->json([
            'pipelines' => $pipelines,
            'by_owner' => $byOwner,
        ]);
    }

    /**
     * @return array<string, array{id: string, name: string, stages: list<array>}>
     */
    private function fetchFunnel(string $orgId, ?string $pipelineId): array
    {
        $dwellExpr = $this->secondsDiffExpression(
            'd.stage_changed_at',
            $this->currentTimestampExpression(),
        );

        $query = DB::table('crm_pipeline_stages as s')
            ->join('crm_pipelines as p', function ($join) use ($orgId) {
                $join->on('p.id', '=', 's.pipeline_id')
                    ->where('p.organization_id', '=', $orgId);
            })
            ->leftJoin('crm_deals as d', function ($join) use ($orgId) {
                $join->on('d.stage_id', '=', 's.id')
                    ->where('d.organization_id', '=', $orgId);
            });

        if ($pipelineId) {
            $query->where('s.pipeline_id', $pipelineId);
        }

        $rows = $query->select(
            'p.id as pipeline_id',
            'p.name as pipeline_name',
            'p.is_default',
            's.id as stage_id',
            's.name as stage_name',
            's.order_index',
            's.is_won',
            's.is_lost',
            's.color',
            DB::raw('COUNT(d.id) as deal_count'),
            DB::raw('COALESCE(SUM(d.value), 0) as total_value'),
            DB::raw("AVG(CASE WHEN d.stage_changed_at IS NOT NULL THEN {$dwellExpr} ELSE NULL END) as avg_dwell_seconds"),
        )
            ->groupBy(
                'p.id',
                'p.name',
                'p.is_default',
                's.id',
                's.name',
                's.order_index',
                's.is_won',
                's.is_lost',
                's.color',
            )
            ->orderBy('p.name')
            ->orderBy('s.order_index')
            ->get();

        $pipelines = [];
        foreach ($rows as $row) {
            if (! isset($pipelines[$row->pipeline_id])) {
                $pipelines[$row->pipeline_id] = [
                    'id' => $row->pipeline_id,
                    'name' => $row->pipeline_name,
                    'is_default' => (bool) $row->is_default,
                    'stages' => [],
                ];
            }
            $pipelines[$row->pipeline_id]['stages'][] = [
                'id' => $row->stage_id,
                'name' => $row->stage_name,
                'order_index' => (int) $row->order_index,
                'is_won' => (bool) $row->is_won,
                'is_lost' => (bool) $row->is_lost,
                'color' => $row->color,
                'deal_count' => (int) $row->deal_count,
                'total_value' => round((float) $row->total_value, 2),
                'avg_dwell_days' => $row->avg_dwell_seconds !== null
                    ? round((float) $row->avg_dwell_seconds / 86400, 1)
                    : null,
            ];
        }

        return $pipelines;
    }

    /**
     * @return array<string, array{won_count: int, lost_count: int, open_count: int, win_rate: float, avg_days_to_close: float|null}>
     */
    private function fetchVelocity(string $orgId, ?string $pipelineId): array
    {
        $closeDiffExpr = $this->secondsDiffExpression('crm_deals.created_at', 'crm_deals.stage_changed_at');

        $query = DB::table('crm_deals')
            ->join('crm_pipeline_stages', 'crm_deals.stage_id', '=', 'crm_pipeline_stages.id')
            ->where('crm_deals.organization_id', $orgId);

        if ($pipelineId) {
            $query->where('crm_deals.pipeline_id', $pipelineId);
        }

        $rows = $query->select(
            'crm_deals.pipeline_id',
            DB::raw('SUM(CASE WHEN crm_pipeline_stages.is_won = 1 THEN 1 ELSE 0 END) as won_count'),
            DB::raw('SUM(CASE WHEN crm_pipeline_stages.is_lost = 1 THEN 1 ELSE 0 END) as lost_count'),
            DB::raw('SUM(CASE WHEN crm_pipeline_stages.is_won = 0 AND crm_pipeline_stages.is_lost = 0 THEN 1 ELSE 0 END) as open_count'),
            DB::raw("AVG(CASE WHEN crm_pipeline_stages.is_won = 1 THEN {$closeDiffExpr} ELSE NULL END) as avg_close_seconds"),
        )
            ->groupBy('crm_deals.pipeline_id')
            ->get();

        $velocity = [];
        foreach ($rows as $row) {
            $won = (int) $row->won_count;
            $lost = (int) $row->lost_count;
            $decided = $won + $lost;

            $velocity[$row->pipeline_id] = [
                'won_count' => $won,
                'lost_count' => $lost,
                'open_count' => (int) $row->open_count,
                'win_rate' => $decided > 0 ? round($won / $decided, 2) : null,
                'avg_days_to_close' => $row->avg_close_seconds !== null
                    ? round((float) $row->avg_close_seconds / 86400, 1)
                    : null,
            ];
        }

        return $velocity;
    }

    /**
     * @return list<array{owner_id: string, owner_name: string, deal_count: int, total_value: float, won_count: int, lost_count: int, open_count: int, win_rate: float|null}>
     */
    private function fetchByOwner(string $orgId, ?string $pipelineId): array
    {
        $query = DB::table('crm_deals')
            ->join('crm_pipeline_stages', 'crm_deals.stage_id', '=', 'crm_pipeline_stages.id')
            ->join('users', 'crm_deals.owner_id', '=', 'users.id')
            ->where('crm_deals.organization_id', $orgId)
            ->whereNotNull('crm_deals.owner_id');

        if ($pipelineId) {
            $query->where('crm_deals.pipeline_id', $pipelineId);
        }

        $rows = $query->select(
            'crm_deals.owner_id',
            'users.name as owner_name',
            DB::raw('COUNT(*) as deal_count'),
            DB::raw('COALESCE(SUM(crm_deals.value), 0) as total_value'),
            DB::raw('SUM(CASE WHEN crm_pipeline_stages.is_won = 1 THEN 1 ELSE 0 END) as won_count'),
            DB::raw('SUM(CASE WHEN crm_pipeline_stages.is_lost = 1 THEN 1 ELSE 0 END) as lost_count'),
            DB::raw('SUM(CASE WHEN crm_pipeline_stages.is_won = 0 AND crm_pipeline_stages.is_lost = 0 THEN 1 ELSE 0 END) as open_count'),
        )
            ->groupBy('crm_deals.owner_id', 'users.name')
            ->orderByDesc('won_count')
            ->get();

        return $rows->map(function ($row) {
            $won = (int) $row->won_count;
            $lost = (int) $row->lost_count;
            $decided = $won + $lost;

            return [
                'owner_id' => $row->owner_id,
                'owner_name' => $row->owner_name,
                'deal_count' => (int) $row->deal_count,
                'total_value' => round((float) $row->total_value, 2),
                'won_count' => $won,
                'lost_count' => $lost,
                'open_count' => (int) $row->open_count,
                'win_rate' => $decided > 0 ? round($won / $decided, 2) : null,
            ];
        })->values()->all();
    }

    private function secondsDiffExpression(string $fromColumn, string $toColumn): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "(strftime('%s', {$toColumn}) - strftime('%s', {$fromColumn}))";
        }

        return "TIMESTAMPDIFF(SECOND, {$fromColumn}, {$toColumn})";
    }

    private function currentTimestampExpression(): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "'now'";
        }

        return 'NOW()';
    }
}
