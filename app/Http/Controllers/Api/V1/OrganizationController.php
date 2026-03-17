<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\UpdateOrganizationRequest;
use App\Http\Requests\Organization\UploadLogoRequest;
use App\Http\Resources\OrganizationResource;
use App\Models\Organization;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;

class OrganizationController extends Controller
{
    /**
     * List organizations the authenticated user belongs to.
     * Outside the org middleware group — no X-Organization-Id header required.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Organization::class);

        $organizations = $request->user()
            ->organizations()
            ->orderBy('name')
            ->get();

        return OrganizationResource::collection($organizations);
    }

    /**
     * Update organization settings (admin only via Gate::before).
     */
    public function update(UpdateOrganizationRequest $request, Organization $organization): OrganizationResource
    {
        $this->ensureOrganizationScope($organization);
        $this->authorize('update', $organization);

        $organization->update($request->validated());

        return new OrganizationResource($organization->fresh());
    }

    /**
     * Upload organization logo (admin only via Gate::before).
     */
    public function uploadLogo(UploadLogoRequest $request, Organization $organization): OrganizationResource
    {
        $this->ensureOrganizationScope($organization);
        $this->authorize('update', $organization);

        if ($organization->logo_url) {
            $oldPath = str_replace('/storage/', '', parse_url($organization->logo_url, PHP_URL_PATH));
            if ($oldPath) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        $path = $request->file('logo')->store('logos', 'public');
        $organization->update(['logo_url' => Storage::disk('public')->url($path)]);

        return new OrganizationResource($organization->fresh());
    }

    /**
     * Ensure the organization matches the current org context.
     * SubstituteBindings runs before the org middleware, so the organization
     * from route model binding may belong to a different org context.
     */
    private function ensureOrganizationScope(Organization $organization): void
    {
        if ($organization->id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
