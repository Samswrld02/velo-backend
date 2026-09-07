<?php

namespace App\Http\Resources;

use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Ticket */
class TicketResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_number' => $this->ticket_number,
            'subject' => $this->subject,
            'description' => $this->description,
            'status' => $this->status->value,
            'priority' => $this->priority->value,
            'type' => $this->type->value,
            'channel' => $this->channel->value,
            'category' => $this->category,
            'tags' => $this->tags ?? [],
            'custom_fields' => $this->custom_fields,
            'assignee_id' => $this->assignee_id,
            'requester_id' => $this->requester_id,
            'created_by' => $this->created_by,
            'organization_id' => $this->organization_id,
            'inbox_id' => $this->inbox_id,
            'requester' => new ContactResource($this->whenLoaded('requester')),
            'assignees' => UserResource::collection($this->whenLoaded('assignees')),
            'inbox' => new InboxResource($this->whenLoaded('inbox')),
            'messages_count' => $this->whenCounted('messages'),
            'sla_deadline' => $this->sla_deadline?->toISOString(),
            'sla_breached' => $this->sla_breached,
            'first_response_sla_deadline' => $this->first_response_sla_deadline?->toISOString(),
            'first_response_sla_breached' => $this->first_response_sla_breached,
            'gmail_thread_id' => $this->gmail_thread_id,
            'due_at' => $this->due_at?->toISOString(),
            'first_response_at' => $this->first_response_at?->toISOString(),
            'resolved_at' => $this->resolved_at?->toISOString(),
            'closed_at' => $this->closed_at?->toISOString(),
            'deleted_at' => $this->deleted_at?->toISOString(),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
