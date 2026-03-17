<?php

namespace App\Policies;

use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\User;

class InboxPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Inbox $inbox): bool
    {
        return InboxUser::where('inbox_id', $inbox->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Inbox $inbox): bool
    {
        return false;
    }

    public function delete(User $user, Inbox $inbox): bool
    {
        return false;
    }
}
