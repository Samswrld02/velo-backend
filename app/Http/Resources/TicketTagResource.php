<?php

namespace App\Http\Resources;

use App\Models\TicketTag;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TicketTag */
class TicketTagResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'color' => $this->color,
            'organization_id' => $this->organization_id,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
