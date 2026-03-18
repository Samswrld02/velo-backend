<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CronExecutionLog extends Model
{
    use HasUuids;

    protected $table = 'cron_execution_log';

    public $timestamps = false;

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
