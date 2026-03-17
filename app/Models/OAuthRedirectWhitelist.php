<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OAuthRedirectWhitelist extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'oauth_redirect_whitelist';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uri',
        'is_active',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            $model->created_at ??= now();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
