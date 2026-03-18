<?php

namespace App\Models;

use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailTemplate extends Model
{
    use BelongsToOrganization, HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'subject',
        'body_html',
        'body_text',
        'organization_id',
        'available_variables',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'available_variables' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Override route model binding to bypass BelongsToOrganization scope.
     *
     * Global templates (organization_id = null) are filtered out by the global
     * scope during SubstituteBindings middleware, which runs before the org
     * middleware binds current_organization_id. The controller's
     * ensureOrganizationScope() handles access control instead.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return static::withoutGlobalScopes()->where($field ?? $this->getRouteKeyName(), $value)->first();
    }
}
