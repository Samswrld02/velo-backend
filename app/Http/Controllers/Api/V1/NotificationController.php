<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Notification::class);

        $inboxIds = $this->accessibleInboxIds($request);

        $notifications = Notification::whereIn('inbox_id', $inboxIds)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $unreadCount = Notification::whereIn('inbox_id', $inboxIds)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'data' => NotificationResource::collection($notifications),
            'unread_count' => $unreadCount,
        ]);
    }

    public function markRead(Notification $notification): JsonResponse
    {
        $this->ensureOrganizationScope($notification);
        $this->authorize('update', $notification);

        $notification->update(['is_read' => true]);

        return (new NotificationResource($notification))
            ->response();
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Notification::class);

        $inboxIds = $this->accessibleInboxIds($request);

        Notification::whereIn('inbox_id', $inboxIds)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['unread_count' => 0]);
    }

    public function destroy(Notification $notification): Response
    {
        $this->ensureOrganizationScope($notification);
        $this->authorize('delete', $notification);

        $notification->delete();

        return response()->noContent();
    }

    /**
     * Get inbox IDs the current user has access to within the current organization.
     * Admins get all org inboxes; regular users get only their InboxUser memberships.
     *
     * @return list<string>
     */
    private function accessibleInboxIds(Request $request): array
    {
        $orgId = app('current_organization_id');

        if ($request->user()->isAdmin()) {
            return Inbox::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->pluck('id')
                ->all();
        }

        return InboxUser::where('user_id', $request->user()->id)
            ->whereHas('inbox', fn ($query) => $query->where('organization_id', $orgId))
            ->pluck('inbox_id')
            ->all();
    }

    /**
     * Ensure the notification belongs to an inbox in the current organization.
     * Notification has no organization_id column — scope is verified via inbox FK.
     * Must bypass all global scopes on Inbox to check cross-org ownership.
     */
    private function ensureOrganizationScope(Notification $notification): void
    {
        $orgId = $notification->inbox()->withoutGlobalScopes()->value('organization_id');

        if (! $orgId || $orgId !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
