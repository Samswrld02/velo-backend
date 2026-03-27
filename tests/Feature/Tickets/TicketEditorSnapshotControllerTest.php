<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketEditorSnapshot;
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
});

test('show returns null state when no snapshot exists', function () {
    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('state', null);
});

test('show returns base64 encoded state when snapshot exists', function () {
    $binaryState = random_bytes(64);

    TicketEditorSnapshot::create([
        'ticket_id' => $this->ticket->id,
        'editor_type' => 'reply',
        'state' => $binaryState,
        'updated_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect(base64_decode($response->json('state')))->toBe($binaryState);
    expect($response->json('updated_at'))->not->toBeNull();
});

test('update creates snapshot via upsert', function () {
    $binaryState = random_bytes(64);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", [
            'state' => base64_encode($binaryState),
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect(base64_decode($response->json('state')))->toBe($binaryState);

    $this->assertDatabaseHas('ticket_editor_snapshots', [
        'ticket_id' => $this->ticket->id,
        'editor_type' => 'reply',
    ]);
});

test('update replaces existing snapshot', function () {
    $initialState = random_bytes(32);
    TicketEditorSnapshot::create([
        'ticket_id' => $this->ticket->id,
        'editor_type' => 'note',
        'state' => $initialState,
        'updated_at' => now(),
    ]);

    $newState = random_bytes(64);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/editor-state/note", [
            'state' => base64_encode($newState),
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect(base64_decode($response->json('state')))->toBe($newState);

    $this->assertDatabaseCount('ticket_editor_snapshots', 1);
});

test('destroy deletes snapshot and returns 204', function () {
    TicketEditorSnapshot::create([
        'ticket_id' => $this->ticket->id,
        'editor_type' => 'reply',
        'state' => random_bytes(32),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    $this->assertDatabaseMissing('ticket_editor_snapshots', [
        'ticket_id' => $this->ticket->id,
        'editor_type' => 'reply',
    ]);
});

test('invalid editor type returns 404', function () {
    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/invalid", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('cross-org ticket returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}/editor-state/reply", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('update without state returns 422', function () {
    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['state']);
});

test('non-inbox-member returns 403', function () {
    $outsider = User::factory()->create();
    UserRole::create(['user_id' => $outsider->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $outsider->id]);

    $this->actingAs($outsider)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('admin bypasses inbox membership check', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $this->actingAs($admin)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", ['X-Organization-Id' => $this->org->id])
        ->assertOk();
});

test('missing X-Organization-Id header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply")
        ->assertStatus(422);
});

test('unauthenticated request returns 401', function () {
    $this->getJson("/api/v1/tickets/{$this->ticket->id}/editor-state/reply", ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});
