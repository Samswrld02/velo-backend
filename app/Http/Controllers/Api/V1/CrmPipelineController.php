<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreCrmPipelineRequest;
use App\Http\Requests\Crm\UpdateCrmPipelineRequest;
use App\Http\Resources\CrmPipelineResource;
use App\Models\CrmPipeline;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class CrmPipelineController extends Controller
{
    private const DEFAULT_STAGES = [
        ['name' => 'Lead', 'color' => '#6b7280', 'order_index' => 0, 'is_won' => false, 'is_lost' => false],
        ['name' => 'Contact gelegd', 'color' => '#3b82f6', 'order_index' => 1, 'is_won' => false, 'is_lost' => false],
        ['name' => 'Offerte verstuurd', 'color' => '#f59e0b', 'order_index' => 2, 'is_won' => false, 'is_lost' => false],
        ['name' => 'Onderhandeling', 'color' => '#8b5cf6', 'order_index' => 3, 'is_won' => false, 'is_lost' => false],
        ['name' => 'Gewonnen', 'color' => '#22c55e', 'order_index' => 4, 'is_won' => true, 'is_lost' => false],
        ['name' => 'Verloren', 'color' => '#ef4444', 'order_index' => 5, 'is_won' => false, 'is_lost' => true],
    ];

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CrmPipeline::class);

        $pipelines = CrmPipeline::where('organization_id', app('current_organization_id'))
            ->with(['stages' => fn ($q) => $q->orderBy('order_index')])
            ->orderBy('name')
            ->get();

        return CrmPipelineResource::collection($pipelines);
    }

    public function show(CrmPipeline $pipeline): CrmPipelineResource
    {
        $this->ensureOrganizationScope($pipeline);
        $this->authorize('view', $pipeline);

        $pipeline->load(['stages' => fn ($q) => $q->orderBy('order_index')]);

        return new CrmPipelineResource($pipeline);
    }

    public function store(StoreCrmPipelineRequest $request): JsonResponse
    {
        $this->authorize('create', CrmPipeline::class);

        $validated = $request->validated();
        $orgId = app('current_organization_id');

        if (! empty($validated['is_default'])) {
            CrmPipeline::where('organization_id', $orgId)
                ->where('is_default', true)
                ->update(['is_default' => false]);
        }

        $pipeline = CrmPipeline::create([
            ...$validated,
            'organization_id' => $orgId,
        ]);

        $pipeline->stages()->createMany(self::DEFAULT_STAGES);

        $pipeline->load(['stages' => fn ($q) => $q->orderBy('order_index')]);

        return (new CrmPipelineResource($pipeline))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCrmPipelineRequest $request, CrmPipeline $pipeline): CrmPipelineResource
    {
        $this->ensureOrganizationScope($pipeline);
        $this->authorize('update', $pipeline);

        $validated = $request->validated();

        if (! empty($validated['is_default'])) {
            CrmPipeline::where('organization_id', $pipeline->organization_id)
                ->where('id', '!=', $pipeline->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);
        }

        $pipeline->update($validated);

        return new CrmPipelineResource(
            $pipeline->fresh()->load(['stages' => fn ($q) => $q->orderBy('order_index')])
        );
    }

    public function destroy(CrmPipeline $pipeline): Response|JsonResponse
    {
        $this->ensureOrganizationScope($pipeline);
        $this->authorize('delete', $pipeline);

        try {
            $pipeline->stages()->delete();
            $pipeline->delete();
        } catch (QueryException) {
            return response()->json([
                'message' => 'Pipeline heeft actieve deals en kan niet worden verwijderd.',
            ], 422);
        }

        return response()->noContent();
    }

    private function ensureOrganizationScope(CrmPipeline $pipeline): void
    {
        if ($pipeline->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
