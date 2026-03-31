<?php

use App\Events\NotificationCreated;
use App\Jobs\CheckDealRotJob;
use App\Models\Contact;
use App\Models\CrmDeal;
use App\Models\CrmPipelineStage;
use App\Models\CronExecutionLog;
use App\Models\CronJob;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Event::fake([NotificationCreated::class]);
});

test('creates deal_rot notification for rotting deal with owner', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();
    $contact = Contact::factory()->create();

    $deal = CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'contact_id' => $contact->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(1);
    $notification = Notification::first();
    expect($notification->type)->toBe('deal_rot');
    expect($notification->crm_deal_id)->toBe($deal->id);
    expect($notification->user_id)->toBe($owner->id);
    expect($notification->subject)->toBe("Deal '{$deal->title}' has gone cold — no activity in 20 days.");
    expect($notification->customer_name)->toBe($contact->name);
});

test('skips deals that are not yet rotting', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();

    CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(5),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('skips deals without owner', function () {
    $stage = CrmPipelineStage::factory()->create();

    CrmDeal::factory()->create([
        'owner_id' => null,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('skips deals in won stage', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->won()->create();

    CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('skips deals in lost stage', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->lost()->create();

    CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('skips deals with rotting_days set to zero', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();

    CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 0,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('deduplicates — does not notify again within rotting window', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();

    CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();
    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(1);
});

test('sends new notification after rotting window elapses', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();

    $deal = CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(30),
        'rotting_days' => 7,
    ]);

    // Create an old notification outside the rotting window
    $oldNotification = Notification::create([
        'crm_deal_id' => $deal->id,
        'user_id' => $owner->id,
        'type' => 'deal_rot',
        'subject' => "Deal '{$deal->title}' has gone cold — no activity in 23 days.",
    ]);
    // Manually backdate the notification beyond the rotting window
    $oldNotification->newQuery()->where('id', $oldNotification->id)->update(['created_at' => now()->subDays(8)]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(2);
});

test('processes multiple rotting deals', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();

    CrmDeal::factory()->count(3)->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(3);
});

test('creates cron_execution_log entry on success', function () {
    $cronJob = CronJob::create([
        'name' => 'Check Deal Rot',
        'function_name' => 'check_deal_rot',
        'interval_minutes' => 15,
        'is_active' => true,
    ]);

    (new CheckDealRotJob)->handle();

    $log = CronExecutionLog::where('job_id', $cronJob->id)->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('success');
    expect($log->completed_at)->not->toBeNull();
});

test('updates cron_job timestamps after run', function () {
    $cronJob = CronJob::create([
        'name' => 'Check Deal Rot',
        'function_name' => 'check_deal_rot',
        'interval_minutes' => 15,
        'is_active' => true,
    ]);

    (new CheckDealRotJob)->handle();

    $cronJob->refresh();
    expect($cronJob->last_run_at)->not->toBeNull();
    expect($cronJob->next_run_at)->not->toBeNull();
});

test('runs without cron_job row', function () {
    $owner = User::factory()->create();
    $stage = CrmPipelineStage::factory()->create();

    CrmDeal::factory()->create([
        'owner_id' => $owner->id,
        'stage_id' => $stage->id,
        'stage_changed_at' => now()->subDays(20),
        'rotting_days' => 14,
    ]);

    (new CheckDealRotJob)->handle();

    expect(Notification::count())->toBe(1);
    expect(CronExecutionLog::count())->toBe(0);
});
