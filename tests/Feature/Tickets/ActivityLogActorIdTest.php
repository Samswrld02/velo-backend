<?php

use App\Enums\AppRole;
use App\Events\TicketUpdated;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Event::fake([TicketUpdated::class]);

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

test('store ticket creates activity log with actor_id', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Actor ID test',
            'priority' => 'normal',
        ], $this->headers)
        ->assertCreated();

    $log = ActivityLog::where('event_type', 'ticket_created')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->user->id);
    expect($log->actor_name)->toBe($this->user->name);
});

test('update ticket status creates activity log with actor_id', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => 'new',
    ]);

    $this->actingAs($this->user)
        ->putJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'in_progress',
        ], $this->headers)
        ->assertOk();

    $log = ActivityLog::where('event_type', 'status_changed')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->user->id);
});

test('activity feed includes actor_id', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    ActivityLog::create([
        'organization_id' => $this->org->id,
        'ticket_id' => $ticket->id,
        'ticket_number' => $ticket->ticket_number,
        'ticket_subject' => $ticket->subject,
        'event_type' => 'ticket_created',
        'actor_name' => $this->user->name,
        'actor_id' => $this->user->id,
        'details' => [],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/dashboard/activity-feed', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            '*' => [
                'id',
                'event_type',
                'actor_name',
                'actor_id',
                'ticket_id',
                'ticket_number',
                'ticket_subject',
                'details',
                'created_at',
            ],
        ]);

    expect($response->json('0.actor_id'))->toBe($this->user->id);
});

test('activity log actor_id is nullable', function () {
    $log = ActivityLog::create([
        'organization_id' => $this->org->id,
        'ticket_number' => 1,
        'ticket_subject' => 'No actor',
        'event_type' => 'ticket_created',
        'actor_name' => 'System',
        'details' => [],
    ]);

    expect($log->actor_id)->toBeNull();
});

test('activity log actor relationship returns user', function () {
    $log = ActivityLog::create([
        'organization_id' => $this->org->id,
        'ticket_number' => 1,
        'ticket_subject' => 'Relationship test',
        'event_type' => 'ticket_created',
        'actor_name' => $this->user->name,
        'actor_id' => $this->user->id,
        'details' => [],
    ]);

    expect($log->actor)->not->toBeNull();
    expect($log->actor->id)->toBe($this->user->id);
});
