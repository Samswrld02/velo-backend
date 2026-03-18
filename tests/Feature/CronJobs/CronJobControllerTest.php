<?php

use App\Enums\AppRole;
use App\Events\CronJobUpdated;
use App\Events\CronLogCreated;
use App\Jobs\SyncGmailInboxJob;
use App\Models\CronExecutionLog;
use App\Models\CronJob;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
});

// --- Authentication & Authorization ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/admin/cron-jobs', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('non-admin user returns 403', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/admin/cron-jobs', ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

// --- Index ---

test('admin can list all cron jobs', function () {
    Event::fake([CronJobUpdated::class]);

    $job1 = CronJob::factory()->create(['name' => 'Alpha Job']);
    $job2 = CronJob::factory()->create(['name' => 'Beta Job']);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/cron-jobs', ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $data = $response->json();
    expect($data)->toHaveCount(2);
    expect($data[0]['name'])->toBe('Alpha Job');
    expect($data[1]['name'])->toBe('Beta Job');
});

test('index returns correct resource shape', function () {
    Event::fake([CronJobUpdated::class]);

    CronJob::factory()->create([
        'name' => 'Gmail Sync',
        'function_name' => 'gmail_sync',
        'interval_minutes' => 5,
        'is_active' => true,
        'last_run_at' => now()->subMinutes(5),
        'next_run_at' => now(),
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/cron-jobs', ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $data = $response->json();
    expect($data[0])->toHaveKeys([
        'id', 'name', 'function_name', 'interval_minutes',
        'is_active', 'last_run_at', 'next_run_at', 'created_at',
    ]);
    expect($data[0])->not->toHaveKey('updated_at');
});

// --- Update ---

test('admin can toggle is_active', function () {
    Event::fake([CronJobUpdated::class]);

    $job = CronJob::factory()->create(['is_active' => true]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/cron-jobs/{$job->id}", [
            'is_active' => false,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('is_active', false);

    expect($job->fresh()->is_active)->toBeFalse();
});

test('admin can update interval_minutes', function () {
    Event::fake([CronJobUpdated::class]);

    $job = CronJob::factory()->create(['interval_minutes' => 5]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/cron-jobs/{$job->id}", [
            'interval_minutes' => 10,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('interval_minutes', 10);

    expect($job->fresh()->interval_minutes)->toBe(10);
});

test('update rejects interval_minutes below 1', function () {
    Event::fake([CronJobUpdated::class]);

    $job = CronJob::factory()->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/cron-jobs/{$job->id}", [
            'interval_minutes' => 0,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('interval_minutes');
});

test('update rejects interval_minutes above 1440', function () {
    Event::fake([CronJobUpdated::class]);

    $job = CronJob::factory()->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/cron-jobs/{$job->id}", [
            'interval_minutes' => 1441,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('interval_minutes');
});

test('update dispatches CronJobUpdated event', function () {
    Event::fake([CronJobUpdated::class]);

    $job = CronJob::factory()->create();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/cron-jobs/{$job->id}", [
            'is_active' => false,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Event::assertDispatched(CronJobUpdated::class, function ($event) use ($job) {
        return $event->cronJobId === $job->id
            && $event->action === 'updated';
    });
});

// --- Trigger ---

test('admin can trigger gmail_sync job', function () {
    Event::fake([CronJobUpdated::class]);
    Queue::fake();

    $job = CronJob::factory()->create(['function_name' => 'gmail_sync']);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/cron-jobs/{$job->id}/trigger", [], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(202)
        ->assertJsonPath('message', 'Job ingepland.');

    Queue::assertPushed(SyncGmailInboxJob::class);
});

test('trigger returns 422 for unknown function_name', function () {
    Event::fake([CronJobUpdated::class]);
    Queue::fake();

    $job = CronJob::factory()->create(['function_name' => 'unknown_job']);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/cron-jobs/{$job->id}/trigger", [], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Onbekende job functienaam.');

    Queue::assertNotPushed(SyncGmailInboxJob::class);
});

test('non-admin cannot trigger jobs', function () {
    Event::fake([CronJobUpdated::class]);

    $job = CronJob::factory()->create(['function_name' => 'gmail_sync']);

    $this->actingAs($this->user)
        ->postJson("/api/v1/admin/cron-jobs/{$job->id}/trigger", [], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

// --- Logs ---

test('admin can view execution logs for a job', function () {
    Event::fake([CronJobUpdated::class, CronLogCreated::class]);

    $job = CronJob::factory()->create();

    CronExecutionLog::create([
        'job_id' => $job->id,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(9),
        'status' => 'success',
        'records_processed' => 14,
        'execution_time_ms' => 12340,
    ]);

    CronExecutionLog::create([
        'job_id' => $job->id,
        'started_at' => now()->subMinutes(5),
        'completed_at' => now()->subMinutes(4),
        'status' => 'failed',
        'error_message' => 'Connection timeout',
        'execution_time_ms' => 5000,
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/cron-jobs/{$job->id}/logs", ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $data = $response->json('data');
    expect($data)->toHaveCount(2);
    // Ordered by started_at DESC — most recent first
    expect($data[0]['status'])->toBe('failed');
    expect($data[1]['status'])->toBe('success');
});

test('logs are paginated with 10 per page', function () {
    Event::fake([CronJobUpdated::class, CronLogCreated::class]);

    $job = CronJob::factory()->create();

    for ($i = 0; $i < 15; $i++) {
        CronExecutionLog::create([
            'job_id' => $job->id,
            'started_at' => now()->subMinutes(15 - $i),
            'status' => 'success',
        ]);
    }

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/cron-jobs/{$job->id}/logs", ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect($response->json('data'))->toHaveCount(10);
    expect($response->json('meta.total'))->toBe(15);
    expect($response->json('meta.per_page'))->toBe(10);
});

test('logs response includes correct resource shape', function () {
    Event::fake([CronJobUpdated::class, CronLogCreated::class]);

    $job = CronJob::factory()->create();

    CronExecutionLog::create([
        'job_id' => $job->id,
        'started_at' => now(),
        'completed_at' => now(),
        'status' => 'success',
        'records_processed' => 7,
        'error_message' => null,
        'execution_time_ms' => 3200,
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/cron-jobs/{$job->id}/logs", ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = $response->json('data.0');
    expect($log)->toHaveKeys([
        'id', 'job_id', 'started_at', 'completed_at',
        'status', 'records_processed', 'error_message', 'execution_time_ms',
    ]);
});

test('logs only returns logs for the specified job', function () {
    Event::fake([CronJobUpdated::class, CronLogCreated::class]);

    $job1 = CronJob::factory()->create();
    $job2 = CronJob::factory()->create();

    CronExecutionLog::create([
        'job_id' => $job1->id,
        'started_at' => now(),
        'status' => 'success',
    ]);

    CronExecutionLog::create([
        'job_id' => $job2->id,
        'started_at' => now(),
        'status' => 'success',
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/cron-jobs/{$job1->id}/logs", ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.job_id'))->toBe($job1->id);
});
