<?php

namespace App\Http\Resources;

use App\Models\DiscordGuild;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DiscordGuild */
class DiscordGuildResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'guild_id' => $this->guild_id,
            'name' => $this->name,
            'channel_id' => $this->channel_id,
            'channel_name' => $this->channel_name,
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
