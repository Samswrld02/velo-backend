<?php

namespace App\Policies;

use App\Models\TicketTag;
use App\Models\User;

class TicketTagPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, TicketTag $tag): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, TicketTag $tag): bool
    {
        return false;
    }

    public function delete(User $user, TicketTag $tag): bool
    {
        return false;
    }
}
