<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreCrmPipelineStageRequest;
use App\Http\Requests\Crm\UpdateCrmPipelineStageRequest;
use App\Http\Resources\CrmPipelineStageResource;
use App\Models\CrmPipeline;
use App\Models\CrmPipelineStage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class CrmPipelineStageController extends Controller
{
    public function index(CrmPipeline $pipeline): AnonymousResourceCollection
    {
        $this->ensurePipelineScope($pipeline);
        $this->authorize('view', $pipeline);

        $stages = $pipeline->stages()->orderBy('order_index')->get();

        return CrmPipelineStageResource::collection($stages);
    }

    public function show(CrmPipeline $pipeline, CrmPipelineStage $stage): CrmPipelineStageResource
    {
        $this->ensurePipelineScope($pipeline);
        $this->ensureStageInPipeline($pipeline, $stage);
        $this->authorize('view', $pipeline);

        return new CrmPipelineStageResource($stage);
    }

    public function store(StoreCrmPipelineStageRequest $request, CrmPipeline $pipeline): JsonResponse
    {
        $this->ensurePipelineScope($pipeline);
        $this->authorize('update', $pipeline);

        $stage = $pipeline->stages()->create($request->validated());

        return (new CrmPipelineStageResource($stage))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCrmPipelineStageRequest $request, CrmPipeline $pipeline, CrmPipelineStage $stage): CrmPipelineStageResource
    {
        $this->ensurePipelineScope($pipeline);
        $this->ensureStageInPipeline($pipeline, $stage);
        $this->authorize('update', $pipeline);

        $stage->update($request->validated());

        return new CrmPipelineStageResource($stage->fresh());
    }

    public function destroy(CrmPipeline $pipeline, CrmPipelineStage $stage): Response|JsonResponse
    {
        $this->ensurePipelineScope($pipeline);
        $this->ensureStageInPipeline($pipeline, $stage);
        $this->authorize('delete', $pipeline);

        try {
            $stage->delete();
        } catch (QueryException) {
            return response()->json([
                'message' => 'Stage heeft actieve deals en kan niet worden verwijderd.',
            ], 422);
        }

        return response()->noContent();
    }

    private function ensurePipelineScope(CrmPipeline $pipeline): void
    {
        if ($pipeline->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }

    private function ensureStageInPipeline(CrmPipeline $pipeline, CrmPipelineStage $stage): void
    {
        if ($stage->pipeline_id !== $pipeline->id) {
            throw new ModelNotFoundException;
        }
    }
}
