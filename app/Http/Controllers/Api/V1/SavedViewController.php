<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SavedView\StoreSavedViewRequest;
use App\Http\Requests\SavedView\UpdateSavedViewRequest;
use App\Http\Resources\SavedViewResource;
use App\Models\SavedView;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SavedViewController extends Controller
{
    /**
     * List authenticated user's saved views.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SavedView::class);

        $views = SavedView::where('user_id', $request->user()->id)
            ->orderBy('name')
            ->limit(100)
            ->get();

        return SavedViewResource::collection($views);
    }

    /**
     * Create a new saved view.
     */
    public function store(StoreSavedViewRequest $request): JsonResponse
    {
        $this->authorize('create', SavedView::class);

        $validated = $request->validated();
        $validated['user_id'] = $request->user()->id;
        $validated['organization_id'] = app('current_organization_id');

        $savedView = DB::transaction(function () use ($validated): SavedView {
            if (! empty($validated['is_default'])) {
                $this->clearExistingDefault(
                    $validated['user_id'],
                    $validated['organization_id'],
                    $validated['default_inbox_id'] ?? null,
                );
            }

            return SavedView::create($validated);
        });

        return (new SavedViewResource($savedView->fresh()))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Show a single saved view.
     */
    public function show(SavedView $savedView): SavedViewResource
    {
        $this->ensureOrganizationScope($savedView);
        $this->authorize('view', $savedView);

        return new SavedViewResource($savedView);
    }

    /**
     * Update a saved view.
     */
    public function update(UpdateSavedViewRequest $request, SavedView $savedView): SavedViewResource
    {
        $this->ensureOrganizationScope($savedView);
        $this->authorize('update', $savedView);

        $validated = $request->validated();

        DB::transaction(function () use ($savedView, $validated): void {
            if (array_key_exists('is_default', $validated) && $validated['is_default']) {
                $this->clearExistingDefault(
                    $savedView->user_id,
                    $savedView->organization_id,
                    $validated['default_inbox_id'] ?? null,
                );
            } elseif (array_key_exists('is_default', $validated) && ! $validated['is_default']) {
                $validated['default_inbox_id'] = null;
            }

            $savedView->update($validated);
        });

        return new SavedViewResource($savedView->fresh());
    }

    /**
     * Share a saved view with the team.
     */
    public function share(Request $request, SavedView $savedView): SavedViewResource
    {
        $this->ensureOrganizationScope($savedView);
        $this->authorize('share', $savedView);

        $savedView->update(['is_shared' => true]);

        return new SavedViewResource($savedView->fresh());
    }

    /**
     * Revoke team-wide sharing on a saved view.
     */
    public function unshare(Request $request, SavedView $savedView): SavedViewResource
    {
        $this->ensureOrganizationScope($savedView);
        $this->authorize('share', $savedView);

        $savedView->update(['is_shared' => false]);

        return new SavedViewResource($savedView->fresh());
    }

    /**
     * List saved views shared by other team members.
     */
    public function sharedIndex(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SavedView::class);

        $views = SavedView::where('is_shared', true)
            ->where('user_id', '!=', $request->user()->id)
            ->with('user')
            ->orderBy('name')
            ->limit(100)
            ->get();

        return SavedViewResource::collection($views);
    }

    /**
     * Delete a saved view.
     */
    public function destroy(SavedView $savedView): Response
    {
        $this->ensureOrganizationScope($savedView);
        $this->authorize('delete', $savedView);

        $savedView->delete();

        return response()->noContent();
    }

    private function ensureOrganizationScope(SavedView $savedView): void
    {
        if ($savedView->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }

    private function clearExistingDefault(string $userId, string $orgId, ?string $inboxId): void
    {
        SavedView::withoutGlobalScope('organization')
            ->where('user_id', $userId)
            ->where('organization_id', $orgId)
            ->where('is_default', true)
            ->where('default_inbox_id', $inboxId)
            ->update(['is_default' => false, 'default_inbox_id' => null]);
    }
}
