<?php

namespace App\Http\Resources;

use App\Models\CrmPipelineStage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CrmPipelineStage */
class CrmPipelineStageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'pipeline_id' => $this->pipeline_id,
            'name' => $this->name,
            'color' => $this->color,
            'order_index' => $this->order_index,
            'is_won' => $this->is_won,
            'is_lost' => $this->is_lost,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
