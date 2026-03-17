<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Task scheduler definitions (BE-27: Cron Jobs & Monitoring)
// Schedule::job(new SyncGmailInboxJob)->everyFiveMinutes();
