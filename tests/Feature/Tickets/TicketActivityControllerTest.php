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

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

function logActivity(Ticket $ticket, string $eventType, array $details = [], ?string $at = null): ActivityLog
{
    $activity = new ActivityLog([
        'organization_id' => $ticket->organization_id,
        'inbox_id' => $ticket->inbox_id,
        'ticket_id' => $ticket->id,
        'ticket_number' => $ticket->ticket_number,
        'ticket_subject' => $ticket->subject,
        'event_type' => $eventType,
        'actor_name' => 'Sam Al Jaboury',
        'actor_id' => null,
        'details' => $details,
    ]);
    $activity->created_at = $at ?? now();
    $activity->save();

    return $activity;
}

test('index returns the activity of the ticket oldest first', function () {
    logActivity($this->ticket, 'status_changed', ['old_value' => 'new', 'new_value' => 'in_progress'], '2026-10-05 10:00:00');
    logActivity($this->ticket, 'assignee_added', ['assignee_name' => 'Jan Jansen'], '2026-10-05 09:30:00');

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/activity", $this->headers)
        ->assertSuccessful()
        ->assertJsonCount(2)
        ->assertJsonPath('0.event_type', 'assignee_added')
        ->assertJsonPath('0.actor_name', 'Sam Al Jaboury')
        ->assertJsonPath('0.details', ['assignee_name' => 'Jan Jansen'])
        ->assertJsonPath('0.created_at', '2026-10-05T09:30:00.000000Z')
        ->assertJsonPath('1.event_type', 'status_changed')
        ->assertJsonStructure([['id', 'event_type', 'actor_name', 'actor_id', 'details', 'created_at']]);
});

test('index only returns activity of this ticket', function () {
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    logActivity($this->ticket, 'status_changed');
    logActivity($otherTicket, 'status_changed');

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/activity", $this->headers)
        ->assertSuccessful()
        ->assertJsonCount(1);
});

test('index is forbidden for a user without access to the ticket', function () {
    $outsider = User::factory()->create();
    UserRole::create(['user_id' => $outsider->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $outsider->id]);

    $this->actingAs($outsider)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/activity", $this->headers)
        ->assertForbidden();
});

test('index returns 404 for a ticket of another organization', function () {
    $otherOrg = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $otherOrg->id, 'user_id' => $this->user->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/activity", ['X-Organization-Id' => $otherOrg->id])
        ->assertNotFound();
});
