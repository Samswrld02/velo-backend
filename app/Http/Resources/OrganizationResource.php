<?php

namespace App\Http\Resources;

use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Organization */
class OrganizationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'external_ref' => $this->external_ref,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'email_address' => $this->email_address,
            'logo_url' => $this->logo_url,
            'brand_colors' => $this->brand_colors,
            'discord_critical_role_id' => $this->discord_critical_role_id,
            'default_email_template_id' => $this->default_email_template_id,
            'signature_template' => $this->signature_template,
            'has_trello_token' => ! empty($this->trello_api_token),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
