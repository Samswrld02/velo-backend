<?php

namespace App\Http\Resources;

use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contact */
class ContactResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'company_name' => $this->company_name,
            'function_title' => $this->function_title,
            'locale' => $this->locale,
            'external_ref' => $this->external_ref,
            'priority' => $this->priority,
            'is_flagged' => $this->is_flagged,
            'trello_board_id' => $this->trello_board_id,
            'trello_board_name' => $this->trello_board_name,
            'trello_board_url' => $this->trello_board_url,
            'organization_id' => $this->organization_id,
            'deleted_at' => $this->deleted_at?->toISOString(),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
