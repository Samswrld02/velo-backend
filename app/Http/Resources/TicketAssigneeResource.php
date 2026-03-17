<?php

namespace App\Http\Resources;

use App\Models\TicketAssignee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TicketAssignee */
class TicketAssigneeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'user_id' => $this->user_id,
            'assigned_at' => $this->assigned_at?->toISOString(),
            'user' => new UserResource($this->whenLoaded('user')),
        ];
    }
}
