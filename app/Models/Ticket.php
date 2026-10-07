<?php

namespace App\Models;

use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Observers\TicketStatusObserver;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy(TicketStatusObserver::class)]
class Ticket extends Model
{
    use BelongsToOrganization, HasFactory, HasUuids, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'inbox_id',
        'organization_id',
        'requester_id',
        'assignee_id',
        'created_by',
        'subject',
        'description',
        'status',
        'priority',
        'type',
        'channel',
        'category',
        'tags',
        'custom_fields',
        'gmail_thread_id',
        'gmail_message_id',
        'sla_deadline',
        'sla_breached',
        'sla_warning_sent_at',
        'first_response_sla_deadline',
        'first_response_sla_breached',
        'due_at',
        'first_response_at',
        'resolved_at',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TicketStatus::class,
            'priority' => TicketPriority::class,
            'type' => TicketType::class,
            'channel' => TicketChannel::class,
            'tags' => 'array',
            'custom_fields' => 'array',
            'sla_breached' => 'boolean',
            'sla_warning_sent_at' => 'datetime',
            'first_response_sla_deadline' => 'datetime',
            'first_response_sla_breached' => 'boolean',
            'due_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'sla_deadline' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'requester_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ticket_assignees', 'ticket_id', 'user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function inbox(): BelongsTo
    {
        return $this->belongsTo(Inbox::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class);
    }

    public function notepadEntries(): HasMany
    {
        return $this->hasMany(TicketNotepadEntry::class);
    }

    public function trelloConnection(): HasOne
    {
        return $this->hasOne(TicketTrelloConnection::class);
    }

    public function assigneeRecords(): HasMany
    {
        return $this->hasMany(TicketAssignee::class);
    }

    public function automationLogs(): HasMany
    {
        return $this->hasMany(AutomationExecutionLog::class);
    }

    public function editorSnapshots(): HasMany
    {
        return $this->hasMany(TicketEditorSnapshot::class);
    }
}
