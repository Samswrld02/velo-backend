<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class InboxUserController extends Controller
{
    public function index(Inbox $inbox): AnonymousResourceCollection
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('view', $inbox);

        $users = $inbox->users()->get();

        return UserResource::collection($users);
    }

    public function store(Request $request, Inbox $inbox): JsonResponse
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('update', $inbox);

        $request->validate([
            'user_id' => ['required', 'uuid', Rule::exists('users', 'id')],
        ]);

        InboxUser::firstOrCreate([
            'inbox_id' => $inbox->id,
            'user_id' => $request->input('user_id'),
        ]);

        return response()->json(null, 201);
    }

    public function destroy(Inbox $inbox, User $user): Response
    {
        $this->ensureOrganizationScope($inbox);
        $this->authorize('update', $inbox);

        InboxUser::where('inbox_id', $inbox->id)
            ->where('user_id', $user->id)
            ->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(Inbox $inbox): void
    {
        if ($inbox->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
