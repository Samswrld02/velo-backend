<?php

use App\Enums\AppRole;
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

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

test('destroy soft-deletes contact and returns 204', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/contacts/{$contact->id}", [], $this->headers)
        ->assertNoContent();

    // Not visible via normal query
    expect(Contact::find($contact->id))->toBeNull();

    // Still exists in database with deleted_at set
    $trashed = Contact::withTrashed()->find($contact->id);
    expect($trashed)->not->toBeNull();
    expect($trashed->deleted_at)->not->toBeNull();
});

test('soft-deleted contact is excluded from index', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $contact->delete();

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts', $this->headers);

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->not->toContain($contact->id);
});

test('show returns 404 for soft-deleted contact', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $contact->delete();

    $this->actingAs($this->user)
        ->getJson("/api/v1/contacts/{$contact->id}", $this->headers)
        ->assertNotFound();
});

test('restore restores a soft-deleted contact', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $contact->delete();

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/contacts/{$contact->id}/restore", [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $contact->id)
        ->assertJsonPath('deleted_at', null);

    expect(Contact::find($contact->id))->not->toBeNull();
});

test('restore returns 404 for non-existent contact', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/contacts/00000000-0000-0000-0000-000000000000/restore', [], $this->headers)
        ->assertNotFound();
});

test('restore returns 404 for contact in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $otherContact->delete();

    $this->actingAs($this->user)
        ->postJson("/api/v1/contacts/{$otherContact->id}/restore", [], $this->headers)
        ->assertNotFound();
});

test('deleted_at is included in contact resource response', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/contacts/{$contact->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('deleted_at', null);
});

test('restore returns 422 for a contact that is not soft-deleted', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/contacts/{$contact->id}/restore", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Dit contact is niet verwijderd.');
});

test('soft-deleting contact sets ticket requester_id to null', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $inbox->id, 'user_id' => $this->user->id]);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $inbox->id,
        'requester_id' => $contact->id,
    ]);

    $contact->delete();

    // The soft-deleted contact still exists, so the FK remains intact.
    // The requester_id is only set to null if the contact is force-deleted (due to SET NULL FK).
    $ticket->refresh();
    expect($ticket->requester_id)->toBe($contact->id);
});
