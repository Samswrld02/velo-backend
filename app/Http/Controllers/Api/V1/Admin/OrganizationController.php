<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreOrganizationRequest;
use App\Http\Requests\Organization\UpdateOrganizationRequest;
use App\Http\Requests\Organization\UploadLogoRequest;
use App\Http\Resources\OrganizationResource;
use App\Http\Resources\UserResource;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\SecurityAuditLog;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class OrganizationController extends Controller
{
    /**
     * List all organizations (admin-only, cross-org).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Organization::class);

        $organizations = Organization::query()
            ->withCount('users')
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));

        return OrganizationResource::collection($organizations);
    }

    /**
     * Create a new organization.
     */
    public function store(StoreOrganizationRequest $request): JsonResponse
    {
        $this->authorize('create', Organization::class);

        $data = $request->validated();

        if (! isset($data['brand_colors'])) {
            $data['brand_colors'] = ['primary' => '#4acd81', 'secondary' => '#1A1F2C'];
        }

        $organization = Organization::create($data);

        $this->logAdminAction(
            $request,
            'admin.organization.created',
            'organization',
            $organization->id,
            ['name' => $organization->name],
        );

        return (new OrganizationResource($organization))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Show a single organization.
     */
    public function show(Organization $organization): OrganizationResource
    {
        $this->authorize('view', $organization);

        $organization->loadCount('users');

        return new OrganizationResource($organization);
    }

    /**
     * Update an organization.
     */
    public function update(UpdateOrganizationRequest $request, Organization $organization): OrganizationResource
    {
        $this->authorize('update', $organization);

        $organization->update($request->validated());

        $this->logAdminAction(
            $request,
            'admin.organization.updated',
            'organization',
            $organization->id,
            ['changes' => array_keys($request->validated())],
        );

        return new OrganizationResource($organization->fresh());
    }

    /**
     * Delete an organization.
     */
    public function destroy(Request $request, Organization $organization): Response|JsonResponse
    {
        $this->authorize('delete', $organization);

        $hasUsers = OrganizationUser::where('organization_id', $organization->id)->exists();
        $hasTickets = Ticket::withoutGlobalScopes()->where('organization_id', $organization->id)->exists();

        if ($hasUsers || $hasTickets) {
            return response()->json([
                'message' => 'Organisatie kan niet worden verwijderd omdat er nog gebruikers of tickets aan zijn gekoppeld.',
            ], 422);
        }

        try {
            $orgName = $organization->name;
            $orgId = $organization->id;
            $organization->delete();

            $this->logAdminAction(
                $request,
                'admin.organization.deleted',
                'organization',
                $orgId,
                ['name' => $orgName],
            );

            return response()->noContent();
        } catch (QueryException) {
            return response()->json([
                'message' => 'Organisatie kan niet worden verwijderd omdat er nog gerelateerde gegevens aan zijn gekoppeld.',
            ], 422);
        }
    }

    /**
     * Upload organization logo.
     */
    public function uploadLogo(UploadLogoRequest $request, Organization $organization): OrganizationResource
    {
        $this->authorize('update', $organization);

        if ($organization->logo_url) {
            $oldPath = str_replace('/storage/', '', parse_url($organization->logo_url, PHP_URL_PATH));
            if ($oldPath) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        $path = $request->file('logo')->store('logos', 'public');
        $organization->update(['logo_url' => Storage::disk('public')->url($path)]);

        $this->logAdminAction(
            $request,
            'admin.organization.logo_uploaded',
            'organization',
            $organization->id,
        );

        return new OrganizationResource($organization->fresh());
    }

    /**
     * List users belonging to an organization.
     */
    public function listUsers(Organization $organization): AnonymousResourceCollection
    {
        $this->authorize('view', $organization);

        $users = $organization->users()->with('roles')->orderBy('name')->get();

        return UserResource::collection($users);
    }

    /**
     * Add a user to an organization.
     */
    public function addUser(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize('update', $organization);

        $request->validate([
            'user_id' => ['required', 'uuid', Rule::exists('users', 'id')],
        ]);

        OrganizationUser::firstOrCreate([
            'organization_id' => $organization->id,
            'user_id' => $request->input('user_id'),
        ]);

        $this->logAdminAction(
            $request,
            'admin.organization.user_added',
            'organization',
            $organization->id,
            ['user_id' => $request->input('user_id')],
        );

        return response()->json(null, 201);
    }

    /**
     * Remove a user from an organization.
     */
    public function removeUser(Request $request, Organization $organization, User $user): Response
    {
        $this->authorize('update', $organization);

        OrganizationUser::where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->delete();

        $this->logAdminAction(
            $request,
            'admin.organization.user_removed',
            'organization',
            $organization->id,
            ['user_id' => $user->id],
        );

        return response()->noContent();
    }

    /**
     * Write a security audit log entry.
     */
    private function logAdminAction(
        Request $request,
        string $action,
        string $resourceType,
        string $resourceId,
        array $details = [],
    ): void {
        SecurityAuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
