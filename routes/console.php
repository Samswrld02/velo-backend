<?php

use App\Jobs\CheckDealRotJob;
use App\Jobs\CheckSlaDeadlinesJob;
use App\Jobs\SyncGmailInboxJob;
use App\Models\CronJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Task scheduler: check cron_jobs table every minute and dispatch due jobs
Schedule::call(function (): void {
    /** @var array<string, callable> */
    $jobMap = [
        'gmail_sync' => fn () => SyncGmailInboxJob::dispatch(),
        'check_sla_deadlines' => fn () => CheckSlaDeadlinesJob::dispatch(),
        'check_deal_rot' => fn () => CheckDealRotJob::dispatch(),
    ];

    CronJob::where('is_active', true)
        ->where(function ($q): void {
            $q->whereNull('next_run_at')
                ->orWhere('next_run_at', '<=', now());
        })
        ->get()
        ->each(function (CronJob $job) use ($jobMap): void {
            if (isset($jobMap[$job->function_name])) {
                ($jobMap[$job->function_name])();
            }
        });
})->everyMinute()->name('cron-jobs-dispatcher')->withoutOverlapping();
