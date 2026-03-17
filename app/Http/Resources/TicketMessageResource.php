<?php

namespace App\Http\Resources;

use App\Enums\MessageAuthorType;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TicketMessage */
class TicketMessageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'author_type' => $this->author_type->value,
            'author_id' => $this->author_id,
            'visibility' => $this->visibility->value,
            'body' => $this->body,
            'via' => $this->via,
            'gmail_message_id' => $this->gmail_message_id,
            'in_reply_to_message_id' => $this->in_reply_to_message_id,
            'author' => $this->resolveAuthor(),
            'created_at' => $this->created_at->toISOString(),
        ];
    }

    private function resolveAuthor(): mixed
    {
        if ($this->author_type === MessageAuthorType::Contact && $this->relationLoaded('authorContact')) {
            return new ContactResource($this->authorContact);
        }

        if ($this->relationLoaded('authorUser')) {
            return new UserResource($this->authorUser);
        }

        return null;
    }
}
