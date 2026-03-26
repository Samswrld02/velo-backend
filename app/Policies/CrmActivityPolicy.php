<?php

namespace App\Policies;

use App\Models\CrmActivity;
use App\Models\User;

class CrmActivityPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CrmActivity $activity): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, CrmActivity $activity): bool
    {
        return $activity->created_by === $user->id;
    }

    public function delete(User $user, CrmActivity $activity): bool
    {
        return $activity->created_by === $user->id;
    }
}
