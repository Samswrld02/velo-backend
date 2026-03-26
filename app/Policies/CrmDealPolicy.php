<?php

namespace App\Policies;

use App\Models\CrmDeal;
use App\Models\User;

class CrmDealPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CrmDeal $deal): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, CrmDeal $deal): bool
    {
        return true;
    }

    public function delete(User $user, CrmDeal $deal): bool
    {
        return $deal->owner_id === $user->id;
    }
}
