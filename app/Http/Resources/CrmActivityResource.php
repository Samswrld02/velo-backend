<?php

namespace App\Http\Resources;

use App\Models\CrmActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CrmActivity */
class CrmActivityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'deal_id' => $this->deal_id,
            'contact_id' => $this->contact_id,
            'assigned_to' => $this->assigned_to,
            'created_by' => $this->created_by,
            'activity_type' => $this->activity_type,
            'title' => $this->title,
            'description' => $this->description,
            'priority' => $this->priority,
            'is_completed' => $this->is_completed,
            'is_overdue' => $this->computeIsOverdue(),
            'due_date' => $this->due_date?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'deal' => $this->whenLoaded('deal', fn () => [
                'id' => $this->deal->id,
                'title' => $this->deal->title,
            ]),
            'contact' => new ContactResource($this->whenLoaded('contact')),
            'assignee' => $this->whenLoaded('assignedTo', fn () => [
                'id' => $this->assignedTo->id,
                'name' => $this->assignedTo->name,
            ]),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }

    private function computeIsOverdue(): bool
    {
        if ($this->is_completed) {
            return false;
        }

        if ($this->due_date === null) {
            return false;
        }

        return $this->due_date->isPast();
    }
}
