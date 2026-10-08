<?php

namespace App\Models;

use App\Events\NotificationCreated;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string|null $inbox_id
 * @property string|null $crm_deal_id
 * @property string|null $user_id
 * @property string|null $ticket_notepad_entry_id
 */
class Notification extends Model
{
    use HasUuids;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'inbox_id',
        'ticket_id',
        'ticket_notepad_entry_id',
        'ticket_message_id',
        'crm_deal_id',
        'user_id',
        'type',
        'customer_name',
        'subject',
        'preview',
        'link_path',
        'ticket_number',
        'is_read',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            $model->created_at ??= now();
        });

        static::created(function (self $notification): void {
            $organizationId = $notification->inbox_id
                ? $notification->inbox()->withoutGlobalScopes()->value('organization_id')
                : ($notification->crm_deal_id
                    ? $notification->crmDeal()->withoutGlobalScopes()->value('organization_id')
                    : ($notification->ticket_id
                        ? $notification->ticket()->withoutGlobalScopes()->value('organization_id')
                        : null));

            if ($organizationId) {
                NotificationCreated::dispatch(
                    $notification->id,
                    $notification->inbox_id,
                    $organizationId,
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function inbox(): BelongsTo
    {
        return $this->belongsTo(Inbox::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function notepadEntry(): BelongsTo
    {
        return $this->belongsTo(TicketNotepadEntry::class, 'ticket_notepad_entry_id');
    }

    public function crmDeal(): BelongsTo
    {
        return $this->belongsTo(CrmDeal::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
