<?php

namespace App\Http\Resources;

use App\Models\BulkOperation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BulkOperation */
class BulkOperationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'operation_type' => $this->operation_type,
            'action' => $this->action,
            'actor_name' => $this->actor_name,
            'ticket_ids' => $this->ticket_ids,
            'ticket_count' => count($this->ticket_ids ?? []),
            'is_undoable' => $this->is_undoable,
            'can_undo' => $this->is_undoable && $this->reverted_at === null && ! $this->expires_at->isPast(),
            'reverted_at' => $this->reverted_at?->toISOString(),
            'expires_at' => $this->expires_at->toISOString(),
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
