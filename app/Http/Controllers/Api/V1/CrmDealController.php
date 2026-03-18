<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\MoveCrmDealRequest;
use App\Http\Requests\Crm\StoreCrmDealRequest;
use App\Http\Requests\Crm\UpdateCrmDealRequest;
use App\Http\Resources\CrmDealResource;
use App\Models\CrmDeal;
use App\Models\CrmPipelineStage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class CrmDealController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CrmDeal::class);

        $perPage = min($request->integer('per_page', 25), 100);

        $deals = QueryBuilder::for(CrmDeal::class)
            ->allowedFilters(
                AllowedFilter::exact('pipeline_id'),
                AllowedFilter::exact('stage_id'),
                AllowedFilter::exact('contact_id'),
                AllowedFilter::exact('owner_id'),
                AllowedFilter::callback('search', function ($query, $value): void {
                    $query->where('title', 'like', "%{$value}%");
                }),
            )
            ->allowedSorts('created_at', 'value', 'expected_close_date', 'title')
            ->defaultSort('-created_at')
            ->with(['contact', 'owner', 'stage'])
            ->paginate($perPage)
            ->withQueryString();

        return CrmDealResource::collection($deals);
    }

    public function show(CrmDeal $deal): CrmDealResource
    {
        $this->ensureOrganizationScope($deal);
        $this->authorize('view', $deal);

        $deal->load(['contact', 'owner', 'stage']);

        return new CrmDealResource($deal);
    }

    public function store(StoreCrmDealRequest $request): JsonResponse
    {
        $this->authorize('create', CrmDeal::class);

        $validated = $request->validated();

        $stage = CrmPipelineStage::findOrFail($validated['stage_id']);
        if ($stage->pipeline_id !== $validated['pipeline_id']) {
            return response()->json([
                'message' => 'Stage behoort niet tot deze pipeline.',
            ], 422);
        }

        $deal = CrmDeal::create([
            ...$validated,
            'organization_id' => app('current_organization_id'),
            'currency' => $validated['currency'] ?? 'EUR',
            'stage_changed_at' => now(),
        ]);

        $deal->load(['contact', 'owner', 'stage']);

        return (new CrmDealResource($deal))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCrmDealRequest $request, CrmDeal $deal): CrmDealResource
    {
        $this->ensureOrganizationScope($deal);
        $this->authorize('update', $deal);

        $deal->update($request->validated());

        $deal->load(['contact', 'owner', 'stage']);

        return new CrmDealResource($deal->fresh()->load(['contact', 'owner', 'stage']));
    }

    public function destroy(CrmDeal $deal): Response
    {
        $this->ensureOrganizationScope($deal);
        $this->authorize('delete', $deal);

        $deal->delete();

        return response()->noContent();
    }

    public function move(MoveCrmDealRequest $request, CrmDeal $deal): CrmDealResource|JsonResponse
    {
        $this->ensureOrganizationScope($deal);
        $this->authorize('update', $deal);

        $stage = CrmPipelineStage::findOrFail($request->stage_id);
        if ($stage->pipeline_id !== $deal->pipeline_id) {
            return response()->json([
                'message' => 'Stage behoort niet tot deze pipeline.',
            ], 422);
        }

        $deal->update([
            'stage_id' => $request->stage_id,
            'stage_changed_at' => now(),
        ]);

        $deal->load(['contact', 'owner', 'stage']);

        return new CrmDealResource($deal->fresh()->load(['contact', 'owner', 'stage']));
    }

    private function ensureOrganizationScope(CrmDeal $deal): void
    {
        if ($deal->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
