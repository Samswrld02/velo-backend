<?php

namespace App\Http\Resources;

use App\Models\Inbox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Inbox */
class InboxResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'name' => $this->name,
            'email_address' => $this->email_address,
            'connection_type' => $this->connection_type,
            'reply_from_email' => $this->reply_from_email,
            'is_active' => $this->is_active,
            'gmail_connected' => $this->connection_type === 'gmail' && ! empty($this->gmail_credentials),
            'sla_policy_id' => $this->sla_policy_id,
            'discord_webhook_url' => $this->discord_webhook_url,
            'discord_log_webhook_url' => $this->discord_log_webhook_url,
            'last_synced_at' => $this->last_synced_at?->toISOString(),
            'users' => UserResource::collection($this->whenLoaded('users')),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
