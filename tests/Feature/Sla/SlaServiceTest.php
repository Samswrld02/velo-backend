<?php

use App\Enums\TicketPriority;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Services\SlaService;
use Carbon\Carbon;

beforeEach(function () {
    $this->service = new SlaService;
    $this->org = Organization::factory()->create();
});

afterEach(function () {
    Carbon::setTestNow(null);
});

test('sets sla_deadline based on active policy resolution_time_hours', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 48,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(48);
});

test('uses priority override when available', function () {
    SlaPolicy::factory()->withPriorityOverrides()->create([
        'organization_id' => $this->org->id,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Critical,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(4);
});

test('falls back to base resolution hours when no override for priority', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 72,
        'priority_overrides' => [
            'critical' => ['resolution_time_hours' => 4],
        ],
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Low,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(72);
});

test('does nothing when no active policy exists', function () {
    SlaPolicy::factory()->inactive()->create([
        'organization_id' => $this->org->id,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->toBeNull();
});

test('does nothing when no policy exists at all', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->toBeNull();
});

test('does nothing when resolution_time_hours is null', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => null,
        'priority_overrides' => [],
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->toBeNull();
});

test('uses correct policy for ticket organization', function () {
    $otherOrg = Organization::factory()->create();

    SlaPolicy::factory()->create([
        'organization_id' => $otherOrg->id,
        'resolution_time_hours' => 24,
        'is_active' => true,
    ]);

    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 72,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(72);
});

test('prefers inbox-assigned policy over org-wide policy', function () {
    $orgPolicy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 72,
        'is_active' => true,
    ]);

    $inboxPolicy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 24,
        'is_active' => true,
    ]);

    $inbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'sla_policy_id' => $inboxPolicy->id,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $inbox->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(24);
});

test('falls back to org-wide policy when inbox has no assigned policy', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 48,
        'is_active' => true,
    ]);

    $inbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'sla_policy_id' => null,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $inbox->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(48);
});

// --- First-Response SLA Deadline Tests ---

test('sets first_response_sla_deadline based on response_time_hours', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'response_time_hours' => 8,
        'resolution_time_hours' => 48,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->first_response_sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->first_response_sla_deadline))->toBe(8);
});

test('uses priority override response_time_hours when present', function () {
    SlaPolicy::factory()->withPriorityOverrides()->create([
        'organization_id' => $this->org->id,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Critical,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->first_response_sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->first_response_sla_deadline))->toBe(1);
});

test('falls back to base response_time_hours when no override for priority', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'response_time_hours' => 12,
        'resolution_time_hours' => 48,
        'priority_overrides' => [
            'critical' => ['resolution_time_hours' => 4, 'response_time_hours' => 1],
        ],
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Low,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->first_response_sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->first_response_sla_deadline))->toBe(12);
});

test('does not set first_response_sla_deadline when response_time_hours is null', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'response_time_hours' => null,
        'resolution_time_hours' => 48,
        'priority_overrides' => [],
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->first_response_sla_deadline)->toBeNull();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(48);
});

test('sets both deadlines in a single update when both hours are non-null', function () {
    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'response_time_hours' => 4,
        'resolution_time_hours' => 24,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->first_response_sla_deadline)->not->toBeNull();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(24);
    expect((int) $ticket->created_at->diffInHours($ticket->first_response_sla_deadline))->toBe(4);
});

// --- Business Hours Tests ---

test('skips non-business hours when business hours configured', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 6, 16, 0, 0)); // Monday 16:00

    SlaPolicy::factory()->withBusinessHours()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 2,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-07 10:00');
});

test('skips non-working days', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 10, 15, 0, 0)); // Friday 15:00

    SlaPolicy::factory()->withBusinessHours()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 4,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-13 11:00');
});

test('ticket created before business hours starts at business hours start', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 6, 7, 0, 0)); // Monday 07:00

    SlaPolicy::factory()->withBusinessHours()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 8,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-06 17:00');
});

test('ticket created after business hours moves deadline to next working day', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 10, 18, 0, 0)); // Friday 18:00

    SlaPolicy::factory()->withBusinessHours()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 4,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-13 13:00');
});

test('falls back to wall clock when business hours fields are null', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 10, 18, 0, 0)); // Friday 18:00

    SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 4,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-10 22:00');
});

test('priority overrides respect business hours', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 10, 15, 0, 0)); // Friday 15:00

    SlaPolicy::factory()->withBusinessHours()->withPriorityOverrides()->create([
        'organization_id' => $this->org->id,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Critical,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->sla_deadline)->not->toBeNull();
    expect($ticket->sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-13 11:00');
});

test('business hours also applies to first response deadline', function () {
    Carbon::setTestNow(Carbon::create(2026, 4, 10, 16, 0, 0)); // Friday 16:00

    SlaPolicy::factory()->withBusinessHours()->create([
        'organization_id' => $this->org->id,
        'response_time_hours' => 4,
        'resolution_time_hours' => 24,
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => TicketPriority::Normal,
        'created_at' => now(),
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect($ticket->first_response_sla_deadline)->not->toBeNull();
    expect($ticket->first_response_sla_deadline->format('Y-m-d H:i'))->toBe('2026-04-13 12:00');
});

test('falls back to org-wide policy when inbox-assigned policy is inactive', function () {
    $orgPolicy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 48,
        'is_active' => true,
    ]);

    $inboxPolicy = SlaPolicy::factory()->inactive()->create([
        'organization_id' => $this->org->id,
        'resolution_time_hours' => 12,
    ]);

    $inbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'sla_policy_id' => $inboxPolicy->id,
    ]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $inbox->id,
        'priority' => TicketPriority::Normal,
    ]);

    $this->service->calculateDeadline($ticket);

    $ticket->refresh();
    expect((int) $ticket->created_at->diffInHours($ticket->sla_deadline))->toBe(48);
});
