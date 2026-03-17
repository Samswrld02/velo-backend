<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
});

test('viewAny is allowed for any authenticated user', function () {
    expect($this->user->can('viewAny', Notification::class))->toBeTrue();
});

test('view is allowed for inbox members', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Test',
        'subject' => 'Test',
        'ticket_number' => $ticket->ticket_number,
    ]);

    expect($this->user->can('view', $notification))->toBeTrue();
});

test('view is denied for non-inbox members', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Test',
        'subject' => 'Test',
        'ticket_number' => $ticket->ticket_number,
    ]);

    expect($this->user->can('view', $notification))->toBeFalse();
});

test('update is allowed for inbox members', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Test',
        'subject' => 'Test',
        'ticket_number' => $ticket->ticket_number,
    ]);

    expect($this->user->can('update', $notification))->toBeTrue();
});

test('delete is denied for non-inbox members', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Test',
        'subject' => 'Test',
        'ticket_number' => $ticket->ticket_number,
    ]);

    expect($this->user->can('delete', $notification))->toBeFalse();
});

test('admin bypasses all notification policy checks', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
    ]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Test',
        'subject' => 'Test',
        'ticket_number' => $ticket->ticket_number,
    ]);

    expect($admin->can('view', $notification))->toBeTrue();
    expect($admin->can('update', $notification))->toBeTrue();
    expect($admin->can('delete', $notification))->toBeTrue();
});
