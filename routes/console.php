<?php

use App\Jobs\CheckSlaDeadlinesJob;
use App\Jobs\SyncGmailInboxJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(SyncGmailInboxJob::class)
    ->everyMinute()
    ->name('sync-gmail-inbox')
    ->withoutOverlapping();

Schedule::job(CheckSlaDeadlinesJob::class)
    ->everyFifteenMinutes()
    ->name('check-sla-deadlines')
    ->withoutOverlapping();
