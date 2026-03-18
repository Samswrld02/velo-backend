<?php

namespace App\Models;

use App\Events\CronLogCreated;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CronExecutionLog extends Model
{
    use HasUuids;

    protected $table = 'cron_execution_log';

    public $timestamps = false;

    protected static function boot(): void
    {
        parent::boot();

        static::created(function (self $log): void {
            CronLogCreated::dispatch($log->id, $log->job_id);
        });
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_id',
        'started_at',
        'completed_at',
        'status',
        'records_processed',
        'error_message',
        'execution_time_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(CronJob::class, 'job_id');
    }
}
