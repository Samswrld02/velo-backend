<?php

namespace App\Policies;

use App\Models\InboxUser;
use App\Models\Ticket;
use App\Models\User;

class TicketPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Ticket $ticket): bool
    {
        return $this->hasInboxAccess($user, $ticket->inbox_id);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Ticket $ticket): bool
    {
        return $this->hasInboxAccess($user, $ticket->inbox_id);
    }

    public function delete(User $user, Ticket $ticket): bool
    {
        return $this->hasInboxAccess($user, $ticket->inbox_id);
    }

    public function restore(User $user, Ticket $ticket): bool
    {
        return $this->hasInboxAccess($user, $ticket->inbox_id);
    }

    private function hasInboxAccess(User $user, ?string $inboxId): bool
    {
        if (! $inboxId) {
            return false;
        }

        return InboxUser::where('inbox_id', $inboxId)
            ->where('user_id', $user->id)
            ->exists();
    }
}
