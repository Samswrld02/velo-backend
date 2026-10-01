<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any authenticated user', function () {
    expect($this->user->can('viewAny', Ticket::class))->toBeTrue();
});

test('view is allowed for inbox members', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('view', $ticket))->toBeTrue();
});

test('view is denied for non-inbox members', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('view', $ticket))->toBeFalse();
});

test('create is allowed for any authenticated user', function () {
    expect($this->user->can('create', Ticket::class))->toBeTrue();
});

test('update is allowed for inbox members', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('update', $ticket))->toBeTrue();
});

test('update is denied for non-inbox members', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('update', $ticket))->toBeFalse();
});

test('delete is denied for non-inbox members', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('delete', $ticket))->toBeFalse();
});

test('admin bypasses all ticket policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($admin->can('view', $ticket))->toBeTrue();
    expect($admin->can('update', $ticket))->toBeTrue();
    expect($admin->can('delete', $ticket))->toBeTrue();
});

test('view is denied when ticket has no inbox_id', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => null,
    ]);

    expect($this->user->can('view', $ticket))->toBeFalse();
});

test('view is allowed for users assigned to the ticket', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    TicketAssignee::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('view', $ticket))->toBeTrue();
});

test('view is denied for users not assigned to the ticket', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('view', $ticket))->toBeFalse();
});

test('update is allowed for users assigned to the ticket', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    TicketAssignee::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('update', $ticket))->toBeTrue();
});

test('delete is allowed for users assigned to the ticket', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    TicketAssignee::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('delete', $ticket))->toBeTrue();
});

test('restore is denied for non-inbox members', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    expect($this->user->can('restore', $ticket))->toBeFalse();
});

test('restore is allowed for users assigned to the ticket', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    TicketAssignee::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->user->id,
    ]);

    expect($this->user->can('restore', $ticket))->toBeTrue();
});
