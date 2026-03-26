<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AppRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class UserRoleController extends Controller
{
    /**
     * List all users system-wide with roles.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', User::class);

        $users = QueryBuilder::for(User::class)
            ->allowedFilters([
                // MySQL uses backslash as the default ESCAPE character for LIKE patterns.
                // This escaping relies on that default behaviour (no explicit ESCAPE clause needed).
                AllowedFilter::callback('search', function ($query, $value): void {
                    $safe = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
                    $query->where(function ($q) use ($safe): void {
                        $q->where('name', 'like', "%{$safe}%")
                            ->orWhere('email', 'like', "%{$safe}%");
                    });
                }),
            ])
            ->with('roles')
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));

        return UserResource::collection($users);
    }

    /**
     * Create a new user account.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $this->authorize('create', User::class);

        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'active' => true,
            'preferences' => User::defaultPreferences(),
        ]);

        if (! empty($validated['role'])) {
            UserRole::create([
                'user_id' => $user->id,
                'role' => AppRole::from($validated['role']),
            ]);
        }

        $user->load('roles');

        $this->logAdminAction(
            $request,
            'admin.user.created',
            'user',
            $user->id,
            ['email' => $user->email, 'role' => $validated['role'] ?? null],
        );

        return (new UserResource($user))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update a user's profile, role, or active status.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource|JsonResponse
    {
        $this->authorize('update', $user);

        $validated = $request->validated();

        // Prevent admin from deactivating themselves
        if (array_key_exists('active', $validated) && ! $validated['active'] && $request->user()->id === $user->id) {
            return response()->json([
                'message' => 'U kunt uw eigen account niet deactiveren.',
            ], 422);
        }

        DB::transaction(function () use ($user, $validated, $request): void {
            // Update profile fields
            $profileFields = array_intersect_key($validated, array_flip(['name', 'email_signature']));
            if (! empty($profileFields)) {
                $user->update($profileFields);
            }

            // Update active status
            if (array_key_exists('active', $validated)) {
                $user->update(['active' => $validated['active']]);

                if (! $validated['active']) {
                    $this->logAdminAction(
                        $request,
                        'admin.user.deactivated',
                        'user',
                        $user->id,
                        ['email' => $user->email],
                    );
                }
            }

            // Update role (delete-and-reinsert)
            if (array_key_exists('role', $validated)) {
                UserRole::where('user_id', $user->id)->delete();

                if ($validated['role'] !== null) {
                    UserRole::create([
                        'user_id' => $user->id,
                        'role' => AppRole::from($validated['role']),
                    ]);
                }
            }

            $this->logAdminAction(
                $request,
                'admin.user.updated',
                'user',
                $user->id,
                ['changes' => array_keys($validated)],
            );
        });

        return new UserResource($user->fresh()->load('roles'));
    }

    /**
     * Soft-delete a user.
     */
    public function destroy(Request $request, User $user): Response|JsonResponse
    {
        $this->authorize('delete', $user);

        if ($request->user()->id === $user->id) {
            return response()->json([
                'message' => 'U kunt uw eigen account niet verwijderen.',
            ], 422);
        }

        DB::transaction(function () use ($user, $request): void {
            $user->update(['active' => false]);
            $user->delete();

            $this->logAdminAction(
                $request,
                'admin.user.deleted',
                'user',
                $user->id,
                ['email' => $user->email],
            );
        });

        return response()->noContent();
    }

    /**
     * Restore a soft-deleted user.
     */
    public function restore(Request $request, string $id): UserResource|JsonResponse
    {
        $user = User::withTrashed()->findOrFail($id);
        $this->authorize('restore', $user);

        if (! $user->trashed()) {
            return response()->json([
                'message' => 'Deze gebruiker is niet verwijderd.',
            ], 422);
        }

        $user->restore();
        $user->update(['active' => true]);

        $this->logAdminAction(
            $request,
            'admin.user.restored',
            'user',
            $user->id,
            ['email' => $user->email],
        );

        return new UserResource($user->load('roles'));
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
