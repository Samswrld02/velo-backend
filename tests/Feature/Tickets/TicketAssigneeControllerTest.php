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
use App\Models\TicketAssignee;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Event;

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

    $this->assignableUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->assignableUser->id]);
});

test('index returns assignees with user relation', function () {
    TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/assignees", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1)
        ->assertJsonStructure([['id', 'ticket_id', 'user_id', 'assigned_at', 'user' => ['id', 'name', 'email']]]);
});

test('store creates assignee and returns 201', function () {
    Event::fake([TicketUpdated::class]);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $this->assignableUser->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonStructure(['id', 'ticket_id', 'user_id', 'assigned_at', 'user' => ['id', 'name']])
        ->assertJsonPath('user_id', $this->assignableUser->id);

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'updated');
});

test('store duplicate user returns 422', function () {
    TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $this->assignableUser->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'Medewerker is al toegewezen aan dit ticket.');
});

test('store non-org-member user returns 422 validation error', function () {
    $outsideUser = User::factory()->create();

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $outsideUser->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['user_id']);
});

test('store creates assignee_added activity log entry', function () {
    Event::fake([TicketUpdated::class]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $this->assignableUser->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $log = ActivityLog::where('event_type', 'assignee_added')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_name)->toBe($this->user->name);
    expect($log->details['assignee_name'])->toBe($this->assignableUser->name);
    expect($log->ticket_id)->toBe($this->ticket->id);
});

test('destroy removes assignee and returns 204', function () {
    Event::fake([TicketUpdated::class]);

    $assignee = TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/assignees/{$assignee->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(TicketAssignee::find($assignee->id))->toBeNull();

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'updated');
});

test('destroy creates assignee_removed activity log entry', function () {
    Event::fake([TicketUpdated::class]);

    $assignee = TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/assignees/{$assignee->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    $log = ActivityLog::where('event_type', 'assignee_removed')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_name)->toBe($this->user->name);
    expect($log->details['assignee_name'])->toBe($this->assignableUser->name);
});

test('ticket from another org returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}/assignees", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy assignee from different ticket returns 404', function () {
    $ticket2 = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    $assignee = TicketAssignee::create(['ticket_id' => $ticket2->id, 'user_id' => $this->assignableUser->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/assignees/{$assignee->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('unauthenticated request returns 401', function () {
    $this->getJson("/api/v1/tickets/{$this->ticket->id}/assignees", ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});
