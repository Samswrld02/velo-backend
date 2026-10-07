<?php

namespace App\Http\Resources;

use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ActivityLog */
class ActivityLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_type' => $this->event_type,
            'actor_name' => $this->actor_name,
            'actor_id' => $this->actor_id,
            'details' => $this->details ?? [],
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
