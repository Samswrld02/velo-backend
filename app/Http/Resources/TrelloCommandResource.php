<?php

namespace App\Http\Resources;

use App\Models\TrelloEmailCommand;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrelloEmailCommand */
class TrelloCommandResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'contact_id' => $this->contact_id,
            'trigger_pattern' => $this->trigger_pattern,
            'action_type' => $this->action_type,
            'trello_list_id' => $this->trello_list_id,
            'trello_list_name' => $this->trello_list_name,
            'card_title_template' => $this->card_title_template,
            'card_description_template' => $this->card_description_template,
            'is_active' => $this->is_active,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toISOString(),
            'contact' => new ContactResource($this->whenLoaded('contact')),
        ];
    }
}
