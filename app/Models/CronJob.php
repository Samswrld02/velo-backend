<?php

namespace App\Models;

use App\Events\CronJobUpdated;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CronJob extends Model
{
    use HasFactory, HasUuids;

    protected static function boot(): void
    {
        parent::boot();

        static::created(function (self $cronJob): void {
            CronJobUpdated::dispatch($cronJob->id, 'created');
        });

        static::updated(function (self $cronJob): void {
            CronJobUpdated::dispatch($cronJob->id, 'updated');
        });

        static::deleted(function (self $cronJob): void {
            CronJobUpdated::dispatch($cronJob->id, 'deleted');
        });
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'function_name',
        'interval_minutes',
        'is_active',
        'last_run_at',
        'next_run_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
        ];
    }

    public function executionLogs(): HasMany
    {
        return $this->hasMany(CronExecutionLog::class, 'job_id');
    }
}
