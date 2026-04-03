<?php

namespace App\Http\Resources;

use App\Models\SavedView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SavedView */
class SavedViewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'name' => $this->name,
            'filter_config' => $this->filter_config,
            'is_default' => $this->is_default,
            'is_shared' => $this->is_shared,
            'default_inbox_id' => $this->default_inbox_id,
            'creator_name' => $this->whenLoaded('user', fn () => $this->user->name),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
