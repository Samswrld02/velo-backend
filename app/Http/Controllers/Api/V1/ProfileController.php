<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\Organization;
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

        $user->update($request->validated());

        return new UserResource($user->fresh()->load('roles'));
    }
}
