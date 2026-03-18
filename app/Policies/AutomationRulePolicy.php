<?php

namespace App\Policies;

use App\Models\InboxAutomationRule;
use App\Models\User;

class AutomationRulePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, InboxAutomationRule $rule): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InboxAutomationRule $rule): bool
    {
        return false;
    }

    public function delete(User $user, InboxAutomationRule $rule): bool
    {
        return false;
    }
}
