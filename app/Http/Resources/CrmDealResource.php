<?php

namespace App\Http\Resources;

use App\Models\CrmDeal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CrmDeal */
class CrmDealResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'pipeline_id' => $this->pipeline_id,
            'stage_id' => $this->stage_id,
            'contact_id' => $this->contact_id,
            'owner_id' => $this->owner_id,
            'title' => $this->title,
            'value' => $this->value,
            'currency' => $this->currency,
            'expected_close_date' => $this->expected_close_date?->toDateString(),
            'probability' => $this->probability,
            'notes' => $this->notes,
            'stage_changed_at' => $this->stage_changed_at?->toISOString(),
            'rotting_days' => $this->rotting_days,
            'is_rotting' => $this->computeIsRotting(),
            'days_since_activity' => $this->computeDaysSinceActivity(),
            'contact' => new ContactResource($this->whenLoaded('contact')),
            'owner' => new UserResource($this->whenLoaded('owner')),
            'stage' => new CrmPipelineStageResource($this->whenLoaded('stage')),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }

    private function computeDaysSinceActivity(): ?int
    {
        if ($this->relationLoaded('stage') && $this->stage) {
            if ($this->stage->is_won || $this->stage->is_lost) {
                return null;
            }
        }

        if (! $this->stage_changed_at) {
            return null;
        }

        return (int) $this->stage_changed_at->diffInDays(now());
    }

    private function computeIsRotting(): bool
    {
        if ($this->relationLoaded('stage') && $this->stage) {
            if ($this->stage->is_won || $this->stage->is_lost) {
                return false;
            }
        }

        if (! $this->stage_changed_at || ! $this->rotting_days) {
            return false;
        }

        return $this->stage_changed_at->diffInDays(now()) >= $this->rotting_days;
    }
}
