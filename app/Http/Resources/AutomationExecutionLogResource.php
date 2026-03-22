<?php

namespace App\Http\Resources;

use App\Models\AutomationExecutionLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AutomationExecutionLog */
class AutomationExecutionLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticket_id,
            'rule_id' => $this->rule_id,
            'action_id' => $this->action_id,
            'event_type' => $this->event_type,
            'action_type' => $this->action_type,
            'action_details' => $this->action_details ?? [],
            'status' => $this->status,
            'error_message' => $this->error_message,
            'executed_at' => $this->executed_at?->toISOString(),
            'rule' => new AutomationRuleResource($this->whenLoaded('rule')),
            'action' => new AutomationActionResource($this->whenLoaded('action')),
        ];
    }
}
