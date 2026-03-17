<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Events\MessageCreated;
use App\Events\TicketUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\TicketMessage\ReplyMessageRequest;
use App\Http\Requests\TicketMessage\StoreMessageRequest;
use App\Http\Resources\TicketMessageResource;
use App\Jobs\SendTicketReplyJob;
use App\Models\ActivityLog;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class TicketMessageController extends Controller
{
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

    public function store(StoreMessageRequest $request, Ticket $ticket): JsonResponse
    {
        $this->ensureOrganizationScope($ticket);
        $this->authorize('update', $ticket);

        $validated = $request->validated();

        $message = $ticket->messages()->create([
            'author_type' => $validated['author_type'],
            'author_id' => $request->user()->id,
            'visibility' => $validated['visibility'],
            'body' => $this->sanitizeHtml($validated['body']),
            'in_reply_to_message_id' => $validated['in_reply_to_message_id'] ?? null,
        ]);

        MessageCreated::dispatch($message->id, $ticket->id, $ticket->organization_id);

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
            'body' => $this->sanitizeHtml($request->validated('body')),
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

    private function sanitizeHtml(string $html): string
    {
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed',
            'p,br,strong,em,u,s,'.
            'a[href|target|rel],'.
            'ul,ol,li,'.
            'h1,h2,h3,h4,h5,h6,'.
            'blockquote,pre,code,'.
            'table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],'.
            'div,span,'.
            'img[src|alt|title|class|style|width|height]'
        );
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);
        $config->set('HTML.TargetBlank', true);

        if (app()->environment('testing')) {
            $config->set('Cache.DefinitionImpl', null);
        } else {
            $config->set('Cache.SerializerPath', storage_path('framework/htmlpurifier'));
        }

        return (new \HTMLPurifier($config))->purify($html);
    }
}
