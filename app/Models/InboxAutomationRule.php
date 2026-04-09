<?php

namespace App\Models;

use Database\Factories\InboxAutomationRuleFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InboxAutomationRule extends Model
{
    /** @use HasFactory<InboxAutomationRuleFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'inbox_id',
        'name',
        'event_type',
        'is_active',
        'conditions',
        'schedule_type',
        'schedule_value',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'conditions' => 'array',
            'schedule_value' => 'integer',
        ];
    }

    public function inbox(): BelongsTo
    {
        return $this->belongsTo(Inbox::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(InboxAutomationAction::class, 'rule_id');
    }
}
