<?php

namespace App\Http\Resources;

use App\Enums\AppRole;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'is_admin' => $this->relationLoaded('roles')
                ? $this->roles->contains(fn (UserRole $r): bool => $r->role === AppRole::Admin)
                : $this->isAdmin(),
            'active' => $this->active,
            'two_factor_enabled' => $this->hasEnabledTwoFactorAuthentication(),
            'email_signature' => $this->email_signature,
            'function_title' => $this->function_title,
            'phone' => $this->phone,
            'organization_email_signature' => $this->whenPivotLoaded('organization_users', fn () => $this->pivot->email_signature),
            'preferences' => $this->preferences,
            'deleted_at' => $this->deleted_at?->toISOString(),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
