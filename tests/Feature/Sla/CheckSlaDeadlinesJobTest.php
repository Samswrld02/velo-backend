<?php

use App\Enums\TicketStatus;
use App\Events\NotificationCreated;
use App\Events\TicketUpdated;
use App\Jobs\CheckSlaDeadlinesJob;
use App\Jobs\SendSlaWarningEmailJob;
use App\Models\CronExecutionLog;
use App\Models\CronJob;
use App\Models\Notification;
use App\Models\Ticket;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Event::fake([TicketUpdated::class, NotificationCreated::class]);
});

test('marks breached tickets with sla_breached flag', function () {
    $ticket = Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    $ticket->refresh();
    expect($ticket->sla_breached)->toBeTrue();
});

test('creates sla_breached notification for breached ticket', function () {
    $ticket = Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(1);
    $notification = Notification::first();
    expect($notification->type)->toBe('sla_breached');
    expect($notification->ticket_id)->toBe($ticket->id);
    expect($notification->inbox_id)->toBe($ticket->inbox_id);
});

test('dispatches TicketUpdated event for breached ticket', function () {
    Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    Event::assertDispatched(TicketUpdated::class, function ($event) {
        return $event->action === 'updated';
    });
});

test('skips already breached tickets', function () {
    Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => true,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('skips resolved tickets', function () {
    Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::Resolved,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(0);
});

test('skips closed tickets', function () {
    Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::Closed,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(0);
});

test('skips tickets with future sla_deadline', function () {
    Ticket::factory()->create([
        'sla_deadline' => now()->addHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(0);
});

test('skips tickets without sla_deadline', function () {
    Ticket::factory()->create([
        'sla_deadline' => null,
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('processes multiple breached tickets', function () {
    Ticket::factory()->count(3)->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(3);
    expect(Notification::count())->toBe(3);
});

test('creates cron_execution_log entry on success', function () {
    $cronJob = CronJob::create([
        'name' => 'Check SLA Deadlines',
        'function_name' => 'check_sla_deadlines',
        'interval_minutes' => 15,
        'is_active' => true,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    $log = CronExecutionLog::where('job_id', $cronJob->id)->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('success');
    expect($log->completed_at)->not->toBeNull();
});

test('updates cron_job timestamps after run', function () {
    $cronJob = CronJob::create([
        'name' => 'Check SLA Deadlines',
        'function_name' => 'check_sla_deadlines',
        'interval_minutes' => 15,
        'is_active' => true,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    $cronJob->refresh();
    expect($cronJob->last_run_at)->not->toBeNull();
    expect($cronJob->next_run_at)->not->toBeNull();
});

test('running twice does not double-breach or double-notify', function () {
    Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();
    (new CheckSlaDeadlinesJob)->handle();

    // sla_breached was set to true on first run; second run skips it
    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(1);
    expect(Notification::count())->toBe(1);
});

test('runs without cron_job row', function () {
    $ticket = Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    // No CronJob exists — job should still process tickets
    (new CheckSlaDeadlinesJob)->handle();

    $ticket->refresh();
    expect($ticket->sla_breached)->toBeTrue();
    expect(Notification::count())->toBe(1);
    expect(CronExecutionLog::count())->toBe(0);
});

test('processes more than 100 tickets via chunking', function () {
    Ticket::factory()->count(105)->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(105);
    expect(Notification::count())->toBe(105);
});

// --- SLA Warning Phase Tests ---

test('sends sla_warning notification for ticket within 30-minute window', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    $ticket = Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => false,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    $ticket->refresh();
    expect($ticket->sla_warning_sent_at)->not->toBeNull();
    expect(Notification::count())->toBe(1);

    $notification = Notification::first();
    expect($notification->type)->toBe('sla_warning');
    expect($notification->ticket_id)->toBe($ticket->id);

    Queue::assertPushed(SendSlaWarningEmailJob::class, function ($job) use ($ticket) {
        return $job->ticketId === $ticket->id;
    });
});

test('skips warning for ticket with sla_warning already sent', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => false,
        'sla_warning_sent_at' => now()->subMinutes(10),
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('skips warning for ticket with deadline more than 30 minutes away', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    Ticket::factory()->create([
        'sla_deadline' => now()->addHour(),
        'sla_breached' => false,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('skips warning for resolved or closed tickets', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => false,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::Resolved,
    ]);

    Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => false,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::Closed,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('skips warning for already breached tickets', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => true,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('warning idempotency — running twice does not double-warn', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => false,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();
    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(1);
    Queue::assertPushed(SendSlaWarningEmailJob::class, 1);
});
