<?php

use App\Enums\TicketStatus;
use App\Events\NotificationCreated;
use App\Events\TicketUpdated;
use App\Jobs\CheckSlaDeadlinesJob;
use App\Jobs\SendSlaWarningEmailJob;
use App\Models\Notification;
use App\Models\Ticket;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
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

test('processes tickets correctly', function () {
    $ticket = Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    $ticket->refresh();
    expect($ticket->sla_breached)->toBeTrue();
    expect(Notification::count())->toBe(1);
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

test('skips breach and warning for waiting_for_customer tickets', function () {
    Queue::fake([SendSlaWarningEmailJob::class]);

    // Breached deadline — should be skipped
    Ticket::factory()->create([
        'sla_deadline' => now()->subHour(),
        'sla_breached' => false,
        'status' => TicketStatus::WaitingForCustomer,
    ]);

    // Warning window — should be skipped
    Ticket::factory()->create([
        'sla_deadline' => now()->addMinutes(20),
        'sla_breached' => false,
        'sla_warning_sent_at' => null,
        'status' => TicketStatus::WaitingForCustomer,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('sla_breached', true)->count())->toBe(0);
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

// --- Retry & Failure Visibility Tests ---

test('tries is set to 3', function () {
    $job = new CheckSlaDeadlinesJob;

    expect($job->tries)->toBe(3);
});

test('backoff returns array of retry delays', function () {
    $job = new CheckSlaDeadlinesJob;
    $backoff = $job->backoff();

    expect($backoff)->toBeArray()
        ->and($backoff)->toHaveCount(2)
        ->and($backoff[0])->toBe(30)
        ->and($backoff[1])->toBe(60);
});

test('failed method logs critical message', function () {
    Log::spy();

    $job = new CheckSlaDeadlinesJob;
    $job->failed(new RuntimeException('DB connection timeout'));

    Log::shouldHaveReceived('critical')
        ->once()
        ->with('CheckSlaDeadlinesJob permanently failed', Mockery::on(function ($context) {
            return $context['error'] === 'DB connection timeout';
        }));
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

// --- First-Response Breach Phase Tests ---

test('marks first_response_sla_breached when deadline passed and no first_response_at', function () {
    $ticket = Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => false,
        'first_response_at' => null,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    $ticket->refresh();
    expect($ticket->first_response_sla_breached)->toBeTrue();
});

test('creates sla_first_response_breached notification', function () {
    $ticket = Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => false,
        'first_response_at' => null,
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(1);
    $notification = Notification::first();
    expect($notification->type)->toBe('sla_first_response_breached');
    expect($notification->ticket_id)->toBe($ticket->id);
    expect($notification->inbox_id)->toBe($ticket->inbox_id);
});

test('dispatches TicketUpdated event for first-response breach', function () {
    Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => false,
        'first_response_at' => null,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    Event::assertDispatched(TicketUpdated::class, function ($event) {
        return $event->action === 'updated';
    });
});

test('skips first-response breach when first_response_at is already set', function () {
    Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => false,
        'first_response_at' => now()->subMinutes(90),
        'status' => TicketStatus::InProgress,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('first_response_sla_breached', true)->count())->toBe(0);
});

test('skips first-response breach when already breached (idempotency)', function () {
    Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => true,
        'first_response_at' => null,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
});

test('skips first-response breach for resolved and closed tickets', function () {
    Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => false,
        'first_response_at' => null,
        'status' => TicketStatus::Resolved,
    ]);

    Ticket::factory()->create([
        'first_response_sla_deadline' => now()->subHour(),
        'first_response_sla_breached' => false,
        'first_response_at' => null,
        'status' => TicketStatus::Closed,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('first_response_sla_breached', true)->count())->toBe(0);
});

test('skips first-response breach when no first_response_sla_deadline', function () {
    Ticket::factory()->create([
        'first_response_sla_deadline' => null,
        'first_response_sla_breached' => false,
        'first_response_at' => null,
        'status' => TicketStatus::New,
    ]);

    (new CheckSlaDeadlinesJob)->handle();

    expect(Notification::count())->toBe(0);
    expect(Ticket::withoutGlobalScopes()->where('first_response_sla_breached', true)->count())->toBe(0);
});
