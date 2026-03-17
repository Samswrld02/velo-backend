<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Events\TicketUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ticket\StoreTicketRequest;
use App\Http\Requests\Ticket\UpdateTicketRequest;
use App\Http\Resources\TicketCollection;
use App\Http\Resources\TicketResource;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class TicketController extends Controller
{
    public function index(Request $request): TicketCollection
    {
        $tickets = QueryBuilder::for(Ticket::class)
            ->allowedFilters(
                AllowedFilter::exact('inbox_id'),
                AllowedFilter::exact('status'),
                AllowedFilter::exact('priority'),
                AllowedFilter::exact('type'),
                AllowedFilter::exact('channel'),
                AllowedFilter::callback('assignee_id', function ($query, $value): void {
                    $query->whereHas('assignees', fn ($q) => $q->where('users.id', $value));
                }),
                AllowedFilter::callback('tag', function ($query, $value): void {
                    $query->whereJsonContains('tags', $value);
                }),
                AllowedFilter::callback('search', function ($query, $value): void {
                    $query->where(function ($q) use ($value): void {
                        $q->where('subject', 'like', "%{$value}%")
                            ->orWhereRaw('CAST(ticket_number AS CHAR) LIKE ?', ["%{$value}%"])
                            ->orWhereHas('requester', fn ($q) => $q->where('name', 'like', "%{$value}%")->orWhere('email', 'like', "%{$value}%"));
                    });
                }),
            )
            ->allowedSorts(
                'created_at',
                'updated_at',
                'ticket_number',
                'priority',
                'status',
                'subject',
            )
            ->defaultSort('-created_at')
            ->with(['requester', 'assignees', 'inbox'])
            ->withCount('messages')
            ->paginate($request->integer('per_page', 25))
            ->withQueryString();

        return new TicketCollection($tickets);
    }

    public function show(Ticket $ticket): TicketResource
    {
        $this->authorize('view', $ticket);

        $ticket->load(['requester', 'assignees', 'inbox'])->loadCount('messages');

        return new TicketResource($ticket);
    }

    public function store(StoreTicketRequest $request): JsonResponse
    {
        $this->authorize('create', Ticket::class);

        $validated = $request->validated();
        $organizationId = app('current_organization_id');
        $user = $request->user();

        if (empty($validated['priority'])) {
            $contact = Contact::find($validated['requester_id']);
            $validated['priority'] = $contact?->priority ?? TicketPriority::Normal->value;
        }

        $ticket = Ticket::create(array_merge($validated, [
            'organization_id' => $organizationId,
            'created_by' => $user->id,
            'status' => TicketStatus::New->value,
            'type' => $validated['type'] ?? TicketType::Incident->value,
            'channel' => $validated['channel'] ?? TicketChannel::Portal->value,
        ]));

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'ticket_created',
            'actor_name' => $user->name,
            'details' => [],
        ]);

        TicketUpdated::dispatch($ticket, 'created');

        $ticket->load(['requester', 'assignees', 'inbox']);

        return (new TicketResource($ticket))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateTicketRequest $request, Ticket $ticket): TicketResource
    {
        $this->authorize('update', $ticket);

        $validated = $request->validated();
        $user = $request->user();
        $organizationId = app('current_organization_id');

        $changes = $this->detectChanges($ticket, $validated);

        if (isset($validated['status'])) {
            $newStatus = TicketStatus::from($validated['status']);
            $validated = array_merge($validated, $this->statusTimestamps($newStatus, $ticket));
        }

        $ticket->update($validated);
        $ticket->refresh();

        foreach ($changes as $change) {
            ActivityLog::create(array_merge($change, [
                'organization_id' => $organizationId,
                'inbox_id' => $ticket->inbox_id,
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'ticket_subject' => $ticket->subject,
                'actor_name' => $user->name,
            ]));
        }

        TicketUpdated::dispatch($ticket, 'updated');

        $ticket->load(['requester', 'assignees', 'inbox'])->loadCount('messages');

        return new TicketResource($ticket);
    }

    public function destroy(Ticket $ticket): Response
    {
        $this->authorize('delete', $ticket);

        TicketUpdated::dispatch($ticket, 'deleted');

        $ticket->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function statusTimestamps(TicketStatus $newStatus, Ticket $ticket): array
    {
        return match ($newStatus) {
            TicketStatus::Resolved => ['resolved_at' => now(), 'closed_at' => null],
            TicketStatus::Closed => ['closed_at' => now()],
            TicketStatus::New,
            TicketStatus::InProgress => ['resolved_at' => null, 'closed_at' => null],
        };
    }

    /** @return array<int, array<string, mixed>> */
    private function detectChanges(Ticket $ticket, array $validated): array
    {
        $changes = [];

        $statusLabels = [
            'new' => 'Nieuw',
            'in_progress' => 'In behandeling',
            'resolved' => 'Opgelost',
            'closed' => 'Gesloten',
        ];

        $priorityLabels = [
            'low' => 'Laag',
            'normal' => 'Normaal',
            'high' => 'Hoog',
            'critical' => 'Kritiek',
        ];

        if (isset($validated['status']) && $validated['status'] !== $ticket->status->value) {
            $changes[] = [
                'event_type' => 'status_changed',
                'details' => [
                    'old_value' => $statusLabels[$ticket->status->value] ?? $ticket->status->value,
                    'new_value' => $statusLabels[$validated['status']] ?? $validated['status'],
                ],
            ];
        }

        if (isset($validated['priority']) && $validated['priority'] !== $ticket->priority->value) {
            $changes[] = [
                'event_type' => 'priority_changed',
                'details' => [
                    'old_value' => $priorityLabels[$ticket->priority->value] ?? $ticket->priority->value,
                    'new_value' => $priorityLabels[$validated['priority']] ?? $validated['priority'],
                ],
            ];
        }

        return $changes;
    }
}
