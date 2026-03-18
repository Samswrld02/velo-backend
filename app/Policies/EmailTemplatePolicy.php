<?php

namespace App\Policies;

use App\Models\EmailTemplate;
use App\Models\User;

class EmailTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, EmailTemplate $template): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, EmailTemplate $template): bool
    {
        return false;
    }

    public function delete(User $user, EmailTemplate $template): bool
    {
        return false;
    }
}
