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
        $userId = $request->user()->id;

        $orgId = app('current_organization_id');

        $notifications = Notification::where(function ($q) use ($inboxIds, $userId, $orgId) {
            $q->whereIn('inbox_id', $inboxIds)
                ->orWhere(fn ($sub) => $sub->where('user_id', $userId)
                    ->whereHas('crmDeal', fn ($d) => $d->withoutGlobalScopes()->where('organization_id', $orgId)))
                ->orWhere(fn ($sub) => $sub->where('user_id', $userId)
                    ->whereNull('inbox_id')
                    ->whereHas('ticket', fn ($t) => $t->withoutGlobalScopes()->where('organization_id', $orgId)));
        })
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $unreadCount = Notification::where(function ($q) use ($inboxIds, $userId, $orgId) {
            $q->whereIn('inbox_id', $inboxIds)
                ->orWhere(fn ($sub) => $sub->where('user_id', $userId)
                    ->whereHas('crmDeal', fn ($d) => $d->withoutGlobalScopes()->where('organization_id', $orgId)))
                ->orWhere(fn ($sub) => $sub->where('user_id', $userId)
                    ->whereNull('inbox_id')
                    ->whereHas('ticket', fn ($t) => $t->withoutGlobalScopes()->where('organization_id', $orgId)));
        })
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
        $userId = $request->user()->id;

        $orgId = app('current_organization_id');

        Notification::where(function ($q) use ($inboxIds, $userId, $orgId) {
            $q->whereIn('inbox_id', $inboxIds)
                ->orWhere(fn ($sub) => $sub->where('user_id', $userId)
                    ->whereHas('crmDeal', fn ($d) => $d->withoutGlobalScopes()->where('organization_id', $orgId)))
                ->orWhere(fn ($sub) => $sub->where('user_id', $userId)
                    ->whereNull('inbox_id')
                    ->whereHas('ticket', fn ($t) => $t->withoutGlobalScopes()->where('organization_id', $orgId)));
        })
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
     * Ensure the notification belongs to the current organization.
     * Scope is verified via inbox FK, crm_deal FK or ticket FK.
     */
    private function ensureOrganizationScope(Notification $notification): void
    {
        $orgId = $notification->inbox_id
            ? $notification->inbox()->withoutGlobalScopes()->value('organization_id')
            : ($notification->crm_deal_id
                ? $notification->crmDeal()->withoutGlobalScopes()->value('organization_id')
                : ($notification->ticket_id
                    ? $notification->ticket()->withoutGlobalScopes()->value('organization_id')
                    : null));

        if (! $orgId || $orgId !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
