<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationExecutionLog extends Model
{
    use HasUuids;

    protected $table = 'automation_execution_log';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'rule_id',
        'action_id',
        'event_type',
        'action_type',
        'action_details',
        'status',
        'error_message',
        'executed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action_details' => 'array',
            'executed_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(InboxAutomationRule::class, 'rule_id');
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(InboxAutomationAction::class, 'action_id');
    }
}
