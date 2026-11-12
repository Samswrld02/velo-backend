<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class TicketActivityController extends Controller
{
    /**
     * Activity of one ticket (status changes, assignments, tags, ...) for the ticket timeline, oldest first.
     */
    public function index(Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $activities = ActivityLog::query()
            ->where('ticket_id', $ticket->id)
            ->orderBy('created_at')
            ->get();

        return ActivityLogResource::collection($activities)->response();
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
