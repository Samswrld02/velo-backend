<?php

namespace App\Models;

use Database\Factories\DiscordGuildFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscordGuild extends Model
{
    /** @use HasFactory<DiscordGuildFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organization_id',
        'guild_id',
        'name',
        'channel_id',
        'channel_name',
        'linked_by_provider_id',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function linkedBy(): BelongsTo
    {
        return $this->belongsTo(UserProvider::class, 'linked_by_provider_id');
    }
}
