<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class TicketNotepadEntry extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'entry_type',
        'content',
        'file_url',
        'file_name',
        'language',
        'order_index',
        'created_by',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Users mentioned with "@" in this entry.
     *
     * @return BelongsToMany<User, $this>
     */
    public function mentionedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ticket_notepad_entry_mentions')->withTimestamps();
    }
}
