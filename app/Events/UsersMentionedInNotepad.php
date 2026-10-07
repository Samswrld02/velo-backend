<?php

namespace App\Events;

use App\Models\TicketNotepadEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UsersMentionedInNotepad
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  Collection<int, User>  $mentionedUsers
     */
    public function __construct(
        public TicketNotepadEntry $entry,
        public User $mentionedBy,
        public Collection $mentionedUsers,
    ) {}
}
