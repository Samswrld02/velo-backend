<?php

namespace App\Events;

use App\Models\TicketMessage;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UsersMentioned
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  TicketNotepadEntry|TicketMessage  $source  The notepad note or internal note the users were mentioned in.
     * @param  Collection<int, User>  $mentionedUsers
     */
    public function __construct(
        public TicketNotepadEntry|TicketMessage $source,
        public User $mentionedBy,
        public Collection $mentionedUsers,
    ) {}
}
