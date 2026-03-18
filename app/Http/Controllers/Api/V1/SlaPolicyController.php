<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SlaPolicy\StoreSlaPolicyRequest;
use App\Http\Requests\SlaPolicy\UpdateSlaPolicyRequest;
use App\Http\Resources\SlaPolicyResource;
use App\Models\SlaPolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class SlaPolicyController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SlaPolicy::class);

        $policies = SlaPolicy::where('organization_id', app('current_organization_id'))
            ->orderBy('name')
            ->get();

        return SlaPolicyResource::collection($policies);
    }

    public function show(SlaPolicy $slaPolicy): SlaPolicyResource
    {
        $this->ensureOrganizationScope($slaPolicy);
        $this->authorize('view', $slaPolicy);

        return new SlaPolicyResource($slaPolicy);
    }

    public function store(StoreSlaPolicyRequest $request): JsonResponse
    {
        $this->authorize('create', SlaPolicy::class);

        $validated = $request->validated();

        $policy = SlaPolicy::create([
            ...$validated,
            'organization_id' => app('current_organization_id'),
        ]);

        return (new SlaPolicyResource($policy))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateSlaPolicyRequest $request, SlaPolicy $slaPolicy): SlaPolicyResource
    {
        $this->ensureOrganizationScope($slaPolicy);
        $this->authorize('update', $slaPolicy);

        $slaPolicy->update($request->validated());

        return new SlaPolicyResource($slaPolicy->fresh());
    }

    public function destroy(SlaPolicy $slaPolicy): Response
    {
        $this->ensureOrganizationScope($slaPolicy);
        $this->authorize('delete', $slaPolicy);

        $slaPolicy->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(SlaPolicy $policy): void
    {
        if ($policy->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
