<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Events\MessageCreated;
use App\Events\TicketUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ticket\StoreTicketRequest;
use App\Http\Requests\Ticket\UpdateTicketRequest;
use App\Http\Resources\TicketCollection;
use App\Http\Resources\TicketResource;
use App\Jobs\ExecuteAutomationRulesJob;
use App\Jobs\SendTicketReplyJob;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Services\SlaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class TicketController extends Controller
{
    public function index(Request $request): TicketCollection
    {
        $this->authorize('viewAny', Ticket::class);

        $perPage = min($request->integer('per_page', 25), 100);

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
                'sla_deadline',
            )
            ->defaultSort('-created_at')
            ->with(['requester', 'assignees', 'inbox'])
            ->withCount('messages')
            ->paginate($perPage)
            ->withQueryString();

        return new TicketCollection($tickets);
    }

    public function show(Ticket $ticket): TicketResource
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $ticket->load(['requester', 'assignees', 'inbox'])->loadCount('messages');

        return new TicketResource($ticket);
    }

    public function store(StoreTicketRequest $request, SlaService $slaService): JsonResponse
    {
        $this->authorize('create', Ticket::class);

        $validated = $request->safe()->except('send_email');
        $organizationId = app('current_organization_id');
        $user = $request->user();

        if (empty($validated['priority'])) {
            $contact = Contact::find($validated['requester_id']);
            $contactPriority = $contact?->priority;
            // Contact.priority is a string; ensure we always pass a string scalar
            if ($contactPriority instanceof TicketPriority) {
                $contactPriority = $contactPriority->value;
            }
            $validated['priority'] = $contactPriority ?? TicketPriority::Normal->value;
        }

        $ticket = Ticket::create(array_merge($validated, [
            'organization_id' => $organizationId,
            'created_by' => $user->id,
            'status' => TicketStatus::New->value,
            'type' => $validated['type'] ?? TicketType::Incident->value,
            'channel' => $validated['channel'] ?? TicketChannel::Portal->value,
        ]));

        // Auto-assign: if inbox has default_assignee_id, add them as assignee
        $inbox = Inbox::find($validated['inbox_id']);
        if ($inbox?->default_assignee_id) {
            TicketAssignee::firstOrCreate([
                'ticket_id' => $ticket->id,
                'user_id' => $inbox->default_assignee_id,
            ]);
        }

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'ticket_created',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => [],
        ]);

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'created');

        $slaService->calculateDeadline($ticket);

        if ($request->boolean('send_email')) {
            $this->startEmail($ticket, $user);
        }

        ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_created', $ticket->id);

        $ticket->load(['requester', 'assignees', 'inbox']);

        return (new TicketResource($ticket))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Start the email conversation: the description becomes the first public message
     * and is emailed to the requester. It is plain text, so it is escaped for the HTML body.
     */
    private function startEmail(Ticket $ticket, User $user): void
    {
        $message = $ticket->messages()->create([
            'author_type' => MessageAuthorType::Agent->value,
            'author_id' => $user->id,
            'visibility' => MessageVisibility::Public->value,
            'body' => nl2br(e($ticket->description)),
            'via' => 'email',
        ]);

        $ticket->update(['first_response_at' => now()]);

        SendTicketReplyJob::dispatch($message->id, $ticket->organization_id);
        MessageCreated::dispatch($message->id, $ticket->id, $ticket->organization_id);
    }

    public function update(UpdateTicketRequest $request, Ticket $ticket): TicketResource
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $validated = $request->validated();
        $user = $request->user();
        $organizationId = app('current_organization_id');

        $changes = $this->detectChanges($ticket, $validated);

        $originalStatus = $ticket->status->value;
        $originalPriority = $ticket->priority->value;

        if (isset($validated['status'])) {
            $newStatus = TicketStatus::from($validated['status']);
            $validated = array_merge($validated, $this->statusTimestamps($newStatus, $ticket));
        }

        $classifiableFields = ['priority', 'type', 'category', 'tags'];
        $incomingClassifiable = array_intersect(array_keys($validated), $classifiableFields);
        $overriddenFields = array_values(array_intersect($incomingClassifiable, $ticket->ai_classified_fields ?? []));
        if ($incomingClassifiable !== []) {
            $remaining = array_values(array_diff($ticket->ai_classified_fields ?? [], $incomingClassifiable));
            $validated['ai_classified_fields'] = $remaining ?: null;
            if ($validated['ai_classified_fields'] === null) {
                $validated['ai_classified'] = false;
            }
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
                'actor_id' => $user->id,
            ]));
        }

        if ($overriddenFields !== []) {
            ActivityLog::create([
                'organization_id' => $organizationId,
                'inbox_id' => $ticket->inbox_id,
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'ticket_subject' => $ticket->subject,
                'event_type' => 'classification_overridden',
                'actor_name' => $user->name,
                'actor_id' => $user->id,
                'details' => ['fields' => array_values($overriddenFields)],
            ]);
        }

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');

        if ($ticket->inbox_id !== null && isset($validated['status']) && $validated['status'] !== $originalStatus) {
            if ($ticket->status === TicketStatus::Closed) {
                ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_closed', $ticket->id);
            }

            if ($ticket->status === TicketStatus::OnHold) {
                ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_on_hold', $ticket->id);
            }

            if ($ticket->status === TicketStatus::WaitingForCustomer) {
                ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'ticket_waiting_for_customer', $ticket->id);
            }
        }

        if ($ticket->inbox_id !== null && isset($validated['priority']) && $validated['priority'] !== $originalPriority) {
            ExecuteAutomationRulesJob::dispatch($ticket->inbox_id, 'priority_changed', $ticket->id);
        }

        $ticket->load(['requester', 'assignees', 'inbox'])->loadCount('messages');

        return new TicketResource($ticket);
    }

    /**
     * Determine whether the ticket moves from a closed state (closed or resolved) back to an open state.
     */
    private function isOpened(TicketStatus $originalStatus, TicketStatus $newStatus): bool
    {
        $closedStatuses = [TicketStatus::Closed, TicketStatus::Resolved];

        return in_array($originalStatus, $closedStatuses, true)
            && ! in_array($newStatus, $closedStatuses, true);
    }

    public function destroy(Request $request, Ticket $ticket): Response
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('delete', $ticket);

        // Capture identifiers before deletion — event uses scalar IDs, not the model
        $ticketId = $ticket->id;
        $organizationId = $ticket->organization_id;
        $user = $request->user();

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticketId,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'ticket_deleted',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => [],
        ]);

        $ticket->delete();

        TicketUpdated::dispatch($ticketId, $organizationId, 'deleted');

        return response()->noContent();
    }

    public function restore(Request $request, string $id): TicketResource|JsonResponse
    {
        $ticket = Ticket::withTrashed()->findOrFail($id);
        $this->ensureOrganizationScope($ticket);
        $this->authorize('restore', $ticket);

        if (! $ticket->trashed()) {
            return response()->json([
                'message' => 'Dit ticket is niet verwijderd.',
                'code' => ErrorCode::TicketNotDeleted->value,
            ], 422);
        }

        $ticket->restore();

        $user = $request->user();
        $organizationId = app('current_organization_id');

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'ticket_restored',
            'actor_name' => $user->name,
            'details' => [],
        ]);

        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'restored');

        $ticket->load(['requester', 'assignees', 'inbox'])->loadCount('messages');

        return new TicketResource($ticket);
    }

    /**
     * Ensure the ticket belongs to the current organization.
     * SubstituteBindings runs before the org middleware, so the BelongsToOrganization
     * global scope is not active during route model binding. This explicit check
     * prevents cross-org ticket existence leaks (returns 404 instead of 403).
     */
    private function ensureOrganizationScope(Ticket $ticket): void
    {
        if ($ticket->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }

    /** @return array<string, mixed> */
    private function statusTimestamps(TicketStatus $newStatus, Ticket $ticket): array
    {
        return match ($newStatus) {
            TicketStatus::Resolved => ['resolved_at' => now(), 'closed_at' => null],
            TicketStatus::Closed => ['closed_at' => now()],
            TicketStatus::New,
            TicketStatus::InProgress,
            TicketStatus::OnHold,
            TicketStatus::WaitingForCustomer => ['resolved_at' => null, 'closed_at' => null],
        };
    }

    /** @return array<int, array<string, mixed>> */
    private function detectChanges(Ticket $ticket, array $validated): array
    {
        $changes = [];

        $statusLabels = [
            'new' => 'Nieuw',
            'in_progress' => 'In behandeling',
            'on_hold' => 'In wacht',
            'waiting_for_customer' => 'Wacht op klant',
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

        if (array_key_exists('tags', $validated)) {
            $oldTags = $ticket->tags ?? [];
            $newTags = $validated['tags'] ?? [];

            foreach (array_diff($newTags, $oldTags) as $tagName) {
                $changes[] = [
                    'event_type' => 'tag_added',
                    'details' => ['tag_name' => $tagName],
                ];
            }

            foreach (array_diff($oldTags, $newTags) as $tagName) {
                $changes[] = [
                    'event_type' => 'tag_removed',
                    'details' => ['tag_name' => $tagName],
                ];
            }
        }

        return $changes;
    }
}
