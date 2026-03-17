<?php

namespace App\Traits;

use App\Enums\AppRole;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Relations\HasMany;

trait HasRoles
{
    public function roles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    public function isAdmin(): bool
    {
        return $this->roles()->where('role', AppRole::Admin->value)->exists();
    }

    public function hasRole(AppRole $role): bool
    {
        return $this->roles()->where('role', $role->value)->exists();
    }
}
