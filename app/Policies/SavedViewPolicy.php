<?php

namespace App\Policies;

use App\Models\SavedView;
use App\Models\User;

class SavedViewPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SavedView $savedView): bool
    {
        return $savedView->user_id === $user->id || $savedView->is_shared;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, SavedView $savedView): bool
    {
        return $savedView->user_id === $user->id;
    }

    public function delete(User $user, SavedView $savedView): bool
    {
        return $savedView->user_id === $user->id;
    }

    public function share(User $user, SavedView $savedView): bool
    {
        return $savedView->user_id === $user->id;
    }
}
