<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Events\TicketAssigned;
use App\Events\TicketUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ticket\StoreTicketAssigneeRequest;
use App\Http\Resources\TicketAssigneeResource;
use App\Models\ActivityLog;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TicketAssigneeController extends Controller
{
    public function index(Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $assignees = $ticket->assigneeRecords()
            ->with('user')
            ->orderBy('assigned_at')
            ->get();

        return TicketAssigneeResource::collection($assignees)->response();
    }

    public function store(StoreTicketAssigneeRequest $request, Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $validated = $request->validated();
        $user = $request->user();
        $organizationId = app('current_organization_id');

        try {
            $assignee = TicketAssignee::create([
                'ticket_id' => $ticket->id,
                'user_id' => $validated['user_id'],
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Medewerker is al toegewezen aan dit ticket.', 'code' => ErrorCode::AssigneeAlreadyExists->value], 422);
        }

        // loads the relationships
        $assignee->load(['user', 'ticket']);

        // dispatch assignment event
        TicketAssigned::dispatch($assignee, $user, $organizationId);

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'assignee_added',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => ['assignee_name' => $assignee->user->name],
        ]);

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');

        return (new TicketAssigneeResource($assignee))
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(Request $request, Ticket $ticket, TicketAssignee $assignee): Response
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        if ($assignee->ticket_id !== $ticket->id) {
            throw new ModelNotFoundException;
        }

        $assignee->load('user');
        $assigneeName = $assignee->user->name;
        $user = $request->user();
        $organizationId = app('current_organization_id');

        $assignee->delete();

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'assignee_removed',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => ['assignee_name' => $assigneeName],
        ]);

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');

        return response()->noContent();
    }

    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
