<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Events\MessageCreated;
use App\Events\TicketUpdated;
use App\Events\UsersMentioned;
use App\Http\Controllers\Controller;
use App\Http\Requests\TicketMessage\ReplyMessageRequest;
use App\Http\Requests\TicketMessage\StoreMessageRequest;
use App\Http\Resources\TicketMessageResource;
use App\Jobs\SendTicketReplyJob;
use App\Models\ActivityLog;
use App\Models\Ticket;
use App\Services\HtmlSanitizerService;
use App\Services\MentionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class TicketMessageController extends Controller
{
    public function __construct(
        private readonly HtmlSanitizerService $sanitizer,
    ) {}

    public function index(Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('view', $ticket);

        $messages = $ticket->messages()
            ->with(['authorUser', 'authorContact'])
            ->orderBy('created_at')
            ->get();

        return TicketMessageResource::collection($messages)->response();
    }

    public function store(StoreMessageRequest $request, Ticket $ticket, MentionService $mentionService): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $validated = $request->validated();

        $user = $request->user();
        $organizationId = app('current_organization_id');

        $message = $ticket->messages()->create([
            'author_type' => $validated['author_type'],
            'author_id' => $user->id,
            'visibility' => $validated['visibility'],
            'body' => $this->sanitizer->sanitize($validated['body']),
            'in_reply_to_message_id' => $validated['in_reply_to_message_id'] ?? null,
        ]);

        if ($validated['visibility'] === MessageVisibility::Internal->value) {
            ActivityLog::create([
                'organization_id' => $organizationId,
                'inbox_id' => $ticket->inbox_id,
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'ticket_subject' => $ticket->subject,
                'event_type' => 'note_added',
                'actor_name' => $user->name,
                'actor_id' => $user->id,
                'details' => [],
            ]);
        }

        MessageCreated::dispatch($message->id, $ticket->id, $ticket->organization_id);

        $newlyMentionedUsers = $mentionService->syncMessageMentions($message, $user);

        if ($newlyMentionedUsers->isNotEmpty()) {
            UsersMentioned::dispatch($message, $user, $newlyMentionedUsers);
        }

        $message->load('authorUser');

        return (new TicketMessageResource($message))
            ->response()
            ->setStatusCode(201);
    }

    public function reply(ReplyMessageRequest $request, Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $user = $request->user();
        $organizationId = app('current_organization_id');

        $message = $ticket->messages()->create([
            'author_type' => MessageAuthorType::Agent->value,
            'author_id' => $user->id,
            'visibility' => MessageVisibility::Public->value,
            'body' => $this->sanitizer->sanitize($request->validated('body')),
            'via' => 'email',
            'in_reply_to_message_id' => $request->validated('in_reply_to_message_id'),
        ]);

        if (! $ticket->first_response_at) {
            $ticket->update(['first_response_at' => now()]);
        }

        ActivityLog::create([
            'organization_id' => $organizationId,
            'inbox_id' => $ticket->inbox_id,
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'ticket_subject' => $ticket->subject,
            'event_type' => 'reply_sent',
            'actor_name' => $user->name,
            'actor_id' => $user->id,
            'details' => [],
        ]);

        SendTicketReplyJob::dispatch($message->id, $organizationId);
        MessageCreated::dispatch($message->id, $ticket->id, $ticket->organization_id);
        TicketUpdated::dispatch($ticket->id, $ticket->organization_id, 'updated');

        $message->load('authorUser');

        return (new TicketMessageResource($message))
            ->response()
            ->setStatusCode(201);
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
}
