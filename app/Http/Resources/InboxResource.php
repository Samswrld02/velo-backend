<?php

namespace App\Http\Resources;

use App\Models\Inbox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Inbox */
class InboxResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email_address' => $this->email_address,
            'connection_type' => $this->connection_type,
            'is_active' => $this->is_active,
            'last_synced_at' => $this->last_synced_at?->toISOString(),
        ];
    }
}
