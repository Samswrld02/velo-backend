<?php

namespace App\Http\Resources;

use App\Models\InboxAutomationRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InboxAutomationRule */
class AutomationRuleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'inbox_id' => $this->inbox_id,
            'name' => $this->name,
            'event_type' => $this->event_type,
            'is_active' => $this->is_active,
            'conditions' => $this->conditions ?? [],
            'actions' => AutomationActionResource::collection($this->whenLoaded('actions')),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
