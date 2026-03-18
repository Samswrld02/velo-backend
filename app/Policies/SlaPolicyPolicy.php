<?php

namespace App\Policies;

use App\Models\SlaPolicy;
use App\Models\User;

class SlaPolicyPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SlaPolicy $policy): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SlaPolicy $policy): bool
    {
        return false;
    }

    public function delete(User $user, SlaPolicy $policy): bool
    {
        return false;
    }
}
