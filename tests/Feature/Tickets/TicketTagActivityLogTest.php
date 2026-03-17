<?php

use App\Enums\AppRole;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

test('update adding a tag creates tag_added activity log', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['existing'],
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'tags' => ['existing', 'billing'],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = ActivityLog::where('event_type', 'tag_added')->first();
    expect($log)->not->toBeNull();
    expect($log->details['tag_name'])->toBe('billing');
    expect($log->actor_name)->toBe($this->user->name);
});

test('update removing a tag creates tag_removed activity log', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['billing', 'urgent'],
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'tags' => ['billing'],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = ActivityLog::where('event_type', 'tag_removed')->first();
    expect($log)->not->toBeNull();
    expect($log->details['tag_name'])->toBe('urgent');
});

test('update with unchanged tags creates no tag activity log entries', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['billing', 'urgent'],
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'tags' => ['billing', 'urgent'],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect(ActivityLog::where('event_type', 'tag_added')->count())->toBe(0);
    expect(ActivityLog::where('event_type', 'tag_removed')->count())->toBe(0);
});

test('update clearing all tags creates tag_removed entries', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['billing', 'urgent'],
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'tags' => [],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect(ActivityLog::where('event_type', 'tag_removed')->count())->toBe(2);
});
