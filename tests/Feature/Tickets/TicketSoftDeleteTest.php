<?php

use App\Enums\AppRole;
use App\Events\TicketUpdated;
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
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

test('destroy soft-deletes ticket and returns 204', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$ticket->id}", [], $this->headers)
        ->assertNoContent();

    // Not visible via normal query
    expect(Ticket::find($ticket->id))->toBeNull();

    // Still exists in database with deleted_at set
    $trashed = Ticket::withTrashed()->find($ticket->id);
    expect($trashed)->not->toBeNull();
    expect($trashed->deleted_at)->not->toBeNull();

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'deleted');
});

test('soft-deleted ticket is excluded from index', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $ticket->delete();

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets', $this->headers);

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->not->toContain($ticket->id);
});

test('show returns 404 for soft-deleted ticket', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $ticket->delete();

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$ticket->id}", $this->headers)
        ->assertNotFound();
});

test('restore restores a soft-deleted ticket', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $ticket->delete();

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$ticket->id}/restore", [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $ticket->id)
        ->assertJsonPath('deleted_at', null);

    expect(Ticket::find($ticket->id))->not->toBeNull();

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'restored');
});

test('restore returns 404 for non-existent ticket', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/00000000-0000-0000-0000-000000000000/restore', [], $this->headers)
        ->assertNotFound();
});

test('restore returns 404 for ticket in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $otherTicket->delete();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$otherTicket->id}/restore", [], $this->headers)
        ->assertNotFound();
});

test('deleted_at is included in ticket resource response', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$ticket->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('deleted_at', null);
});

test('user without inbox access cannot restore ticket', function () {
    $otherUser = User::factory()->create();
    UserRole::create(['user_id' => $otherUser->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $ticket->delete();

    $this->actingAs($otherUser)
        ->postJson("/api/v1/tickets/{$ticket->id}/restore", [], $this->headers)
        ->assertForbidden();
});

test('restore returns 422 for a ticket that is not soft-deleted', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$ticket->id}/restore", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Dit ticket is niet verwijderd.');
});

test('admin can restore ticket without inbox access via Gate::before bypass', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $ticket->delete();

    $this->actingAs($admin)
        ->postJson("/api/v1/tickets/{$ticket->id}/restore", [], $this->headers)
        ->assertOk()
        ->assertJsonPath('id', $ticket->id);
});
