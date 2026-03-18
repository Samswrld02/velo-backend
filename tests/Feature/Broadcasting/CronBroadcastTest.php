<?php

use App\Events\CronJobUpdated;
use App\Events\CronLogCreated;
use App\Models\CronExecutionLog;
use App\Models\CronJob;
use Illuminate\Support\Facades\Event;

// --- CronJobUpdated ---

test('creating a CronJob dispatches CronJobUpdated with action created', function () {
    Event::fake([CronJobUpdated::class]);

    $cronJob = CronJob::create([
        'name' => 'Test Job',
        'function_name' => 'test_function',
        'interval_minutes' => 5,
        'is_active' => true,
    ]);

    Event::assertDispatched(CronJobUpdated::class, function ($event) use ($cronJob) {
        return $event->cronJobId === $cronJob->id
            && $event->action === 'created';
    });
});

test('updating a CronJob dispatches CronJobUpdated with action updated', function () {
    Event::fake([CronJobUpdated::class]);

    $cronJob = CronJob::create([
        'name' => 'Test Job',
        'function_name' => 'test_function',
        'interval_minutes' => 5,
        'is_active' => true,
    ]);

    Event::fake([CronJobUpdated::class]);

    $cronJob->update(['is_active' => false]);

    Event::assertDispatched(CronJobUpdated::class, function ($event) use ($cronJob) {
        return $event->cronJobId === $cronJob->id
            && $event->action === 'updated';
    });
});

test('deleting a CronJob dispatches CronJobUpdated with action deleted', function () {
    Event::fake([CronJobUpdated::class]);

    $cronJob = CronJob::create([
        'name' => 'Test Job',
        'function_name' => 'test_function',
        'interval_minutes' => 5,
        'is_active' => true,
    ]);

    $cronJobId = $cronJob->id;

    Event::fake([CronJobUpdated::class]);

    $cronJob->delete();

    Event::assertDispatched(CronJobUpdated::class, function ($event) use ($cronJobId) {
        return $event->cronJobId === $cronJobId
            && $event->action === 'deleted';
    });
});

// --- CronLogCreated ---

test('creating a CronExecutionLog dispatches CronLogCreated', function () {
    Event::fake([CronJobUpdated::class]);

    $cronJob = CronJob::create([
        'name' => 'Test Job',
        'function_name' => 'test_function',
        'interval_minutes' => 5,
        'is_active' => true,
    ]);

    Event::fake([CronLogCreated::class]);

    $log = CronExecutionLog::create([
        'job_id' => $cronJob->id,
        'started_at' => now(),
        'status' => 'running',
    ]);

    Event::assertDispatched(CronLogCreated::class, function ($event) use ($log, $cronJob) {
        return $event->logId === $log->id
            && $event->jobId === $cronJob->id;
    });
});
