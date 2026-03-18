<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreCrmActivityRequest;
use App\Http\Requests\Crm\UpdateCrmActivityRequest;
use App\Http\Resources\CrmActivityResource;
use App\Models\CrmActivity;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class CrmActivityController extends Controller
{
    /**
     * List CRM activities for the current organization.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CrmActivity::class);

        $perPage = min($request->integer('per_page', 25), 100);

        $activities = QueryBuilder::for(
            CrmActivity::where('organization_id', app('current_organization_id'))
                ->orderByRaw('due_date IS NULL, due_date ASC')
        )
            ->allowedFilters(
                AllowedFilter::exact('deal_id'),
                AllowedFilter::exact('contact_id'),
                AllowedFilter::exact('type', 'activity_type'),
                AllowedFilter::callback('is_completed', function ($query, $value): void {
                    $query->where('is_completed', filter_var($value, FILTER_VALIDATE_BOOLEAN));
                }),
            )
            ->allowedSorts('due_date', 'created_at', 'title', 'priority')
            ->with(['deal', 'contact', 'assignedTo'])
            ->paginate($perPage)
            ->withQueryString();

        return CrmActivityResource::collection($activities);
    }

    /**
     * Show a single CRM activity.
     */
    public function show(CrmActivity $activity): CrmActivityResource
    {
        $this->ensureOrganizationScope($activity);
        $this->authorize('view', $activity);

        $activity->load(['deal', 'contact', 'assignedTo']);

        return new CrmActivityResource($activity);
    }

    /**
     * Create a new CRM activity.
     */
    public function store(StoreCrmActivityRequest $request): JsonResponse
    {
        $this->authorize('create', CrmActivity::class);

        $validated = $request->validated();
        $validated['organization_id'] = app('current_organization_id');
        $validated['created_by'] = $request->user()->id;

        if (! empty($validated['is_completed']) && empty($validated['completed_at'])) {
            $validated['completed_at'] = now();
        }

        $activity = CrmActivity::create($validated);

        return (new CrmActivityResource($activity->fresh()->load(['deal', 'contact', 'assignedTo'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update an existing CRM activity.
     */
    public function update(UpdateCrmActivityRequest $request, CrmActivity $activity): CrmActivityResource
    {
        $this->ensureOrganizationScope($activity);
        $this->authorize('update', $activity);

        $validated = $request->validated();

        if (array_key_exists('is_completed', $validated)) {
            if ($validated['is_completed'] && ! $activity->is_completed) {
                $validated['completed_at'] ??= now();
            } elseif (! $validated['is_completed']) {
                $validated['completed_at'] = null;
            }
        }

        $activity->update($validated);

        return new CrmActivityResource($activity->fresh()->load(['deal', 'contact', 'assignedTo']));
    }

    /**
     * Delete a CRM activity.
     */
    public function destroy(CrmActivity $activity): Response
    {
        $this->ensureOrganizationScope($activity);
        $this->authorize('delete', $activity);

        $activity->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(CrmActivity $activity): void
    {
        if ($activity->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
