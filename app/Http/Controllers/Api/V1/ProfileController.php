<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProfileController extends Controller
{
    /**
     * List all users in the current organization.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $organization = Organization::findOrFail(app('current_organization_id'));

        $users = $organization->users()->with('roles')->orderBy('name')->get();

        return UserResource::collection($users);
    }

    /**
     * Update the authenticated user's own profile.
     */
    public function update(UpdateProfileRequest $request, User $user): UserResource
    {
        if ($user->id !== $request->user()->id) {
            abort(403);
        }

        $validated = $request->validated();

        // Separate per-org signature from user-level fields
        $userData = collect($validated)->except('organization_email_signature')->all();

        // Preserve unknown preference keys (e.g. theme) while the nested
        // validation rules enforce correct types for known keys.
        if ($request->has('preferences')) {
            $userData['preferences'] = $request->input('preferences');
        }

        $user->update($userData);

        // Handle per-org email signature via pivot table
        if (array_key_exists('organization_email_signature', $validated)) {
            $orgId = app('current_organization_id');
            OrganizationUser::where('organization_id', $orgId)
                ->where('user_id', $user->id)
                ->update(['email_signature' => $validated['organization_email_signature']]);
        }

        // Reload through org relationship so pivot data is available in UserResource
        $fresh = Organization::findOrFail(app('current_organization_id'))
            ->users()->with('roles')->where('users.id', $user->id)->firstOrFail();

        return new UserResource($fresh);
    }
}
