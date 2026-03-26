<?php

namespace App\Policies;

use App\Models\EmailBlockPattern;
use App\Models\User;

class EmailBlockPatternPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, EmailBlockPattern $pattern): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, EmailBlockPattern $pattern): bool
    {
        return false;
    }

    public function delete(User $user, EmailBlockPattern $pattern): bool
    {
        return false;
    }
}
