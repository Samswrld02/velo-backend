<?php

namespace App\Policies;

use App\Models\CrmPipeline;
use App\Models\User;

class CrmPipelinePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CrmPipeline $pipeline): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, CrmPipeline $pipeline): bool
    {
        return false;
    }

    public function delete(User $user, CrmPipeline $pipeline): bool
    {
        return false;
    }
}
