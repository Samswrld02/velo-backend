<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'external_ref',
        'phone',
        'email',
        'address',
        'email_address',
        'logo_url',
        'brand_colors',
        'trello_api_token',
        'discord_critical_role_id',
        'default_email_template_id',
        'signature_template',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'brand_colors' => 'array',
            'trello_api_token' => 'encrypted',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_users')
            ->withPivot('email_signature');
    }

    public function inboxes(): HasMany
    {
        return $this->hasMany(Inbox::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function emailTemplates(): HasMany
    {
        return $this->hasMany(EmailTemplate::class);
    }

    public function defaultEmailTemplate(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class, 'default_email_template_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(TicketTag::class);
    }

    public function crmPipelines(): HasMany
    {
        return $this->hasMany(CrmPipeline::class);
    }

    public function discordGuilds(): HasMany
    {
        return $this->hasMany(DiscordGuild::class);
    }
}
