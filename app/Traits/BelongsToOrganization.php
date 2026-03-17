<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $builder): void {
            if (app()->bound('current_organization_id')) {
                $builder->where(
                    (new static)->qualifyColumn('organization_id'),
                    app('current_organization_id')
                );
            }
        });
    }
}
