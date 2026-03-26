<?php

namespace App\Jobs;

use App\Models\CrmDeal;
use App\Models\CronExecutionLog;
use App\Models\CronJob;
use App\Models\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class CheckDealRotJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public function handle(): void
    {
        $cronJob = CronJob::where('function_name', 'check_deal_rot')->first();
        $executionLog = null;
        $startTime = now();
        $processed = 0;

        if ($cronJob) {
            $executionLog = CronExecutionLog::create([
                'job_id' => $cronJob->id,
                'started_at' => $startTime,
                'status' => 'running',
            ]);
        }

        try {
            CrmDeal::withoutGlobalScopes()
                ->with(['stage', 'contact'])
                ->whereNotNull('owner_id')
                ->whereNotNull('stage_changed_at')
                ->whereNotNull('rotting_days')
                ->where('rotting_days', '>', 0)
                ->whereHas('stage', fn ($q) => $q->where('is_won', false)->where('is_lost', false))
                ->chunkById(100, function ($deals) use (&$processed): void {
                    foreach ($deals as $deal) {
                        $daysSinceActivity = (int) $deal->stage_changed_at->diffInDays(now());

                        if ($daysSinceActivity < $deal->rotting_days) {
                            continue;
                        }

                        // Deduplicate: skip if a deal_rot notification already exists for this deal today
                        $alreadyNotified = Notification::where('crm_deal_id', $deal->id)
                            ->where('type', 'deal_rot')
                            ->where('created_at', '>=', now()->startOfDay())
                            ->exists();

                        if ($alreadyNotified) {
                            continue;
                        }

                        Notification::create([
                            'crm_deal_id' => $deal->id,
                            'user_id' => $deal->owner_id,
                            'type' => 'deal_rot',
                            'subject' => $deal->title,
                            'customer_name' => $deal->contact?->name,
                        ]);

                        $processed++;
                    }
                });

            if ($executionLog) {
                $executionLog->update([
                    'completed_at' => now(),
                    'status' => 'success',
                    'records_processed' => $processed,
                    'execution_time_ms' => now()->diffInMilliseconds($startTime),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('CheckDealRotJob failed: '.$e->getMessage());

            if ($executionLog) {
                $executionLog->update([
                    'completed_at' => now(),
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'execution_time_ms' => now()->diffInMilliseconds($startTime),
                ]);
            }

            throw $e;
        }

        if ($cronJob) {
            $cronJob->update([
                'last_run_at' => now(),
                'next_run_at' => now()->addMinutes(15),
            ]);
        }
    }
}
