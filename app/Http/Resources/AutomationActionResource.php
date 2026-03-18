<?php

namespace App\Http\Resources;

use App\Models\InboxAutomationAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InboxAutomationAction */
class AutomationActionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rule_id' => $this->rule_id,
            'action_type' => $this->action_type,
            'action_config' => $this->action_config ?? [],
            'template_id' => $this->template_id,
            'order_index' => $this->order_index,
            'template' => new EmailTemplateResource($this->whenLoaded('template')),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
