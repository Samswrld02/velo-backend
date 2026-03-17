<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Index ---

test('inbox member can list inbox users', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/inboxes/{$this->inbox->id}/users", $this->headers);

    $response->assertOk()
        ->assertJsonCount(1);
});

test('admin can list inbox users', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/inboxes/{$this->inbox->id}/users", $this->headers);

    $response->assertOk()
        ->assertJsonCount(1);
});

test('non-member non-admin cannot list inbox users', function () {
    $this->actingAs($this->user)
        ->getJson("/api/v1/inboxes/{$this->inbox->id}/users", $this->headers)
        ->assertForbidden();
});

test('cross-org inbox returns 404 for user list', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->admin)
        ->getJson("/api/v1/inboxes/{$otherInbox->id}/users", $this->headers)
        ->assertNotFound();
});

// --- Store ---

test('admin can add user to inbox', function () {
    $newUser = User::factory()->create();

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/inboxes/{$this->inbox->id}/users", [
            'user_id' => $newUser->id,
        ], $this->headers);

    $response->assertStatus(201);

    $this->assertDatabaseHas('inbox_users', [
        'inbox_id' => $this->inbox->id,
        'user_id' => $newUser->id,
    ]);
});

test('adding same user twice is idempotent', function () {
    $newUser = User::factory()->create();
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $newUser->id]);

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/inboxes/{$this->inbox->id}/users", [
            'user_id' => $newUser->id,
        ], $this->headers);

    $response->assertStatus(201);

    expect(InboxUser::where('inbox_id', $this->inbox->id)->where('user_id', $newUser->id)->count())->toBe(1);
});

test('non-admin cannot add user to inbox', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);
    $newUser = User::factory()->create();

    $this->actingAs($this->user)
        ->postJson("/api/v1/inboxes/{$this->inbox->id}/users", [
            'user_id' => $newUser->id,
        ], $this->headers)
        ->assertForbidden();
});

test('store validates user_id exists', function () {
    $this->actingAs($this->admin)
        ->postJson("/api/v1/inboxes/{$this->inbox->id}/users", [
            'user_id' => '00000000-0000-0000-0000-000000000000',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['user_id']);
});

// --- Destroy ---

test('admin can remove user from inbox', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/inboxes/{$this->inbox->id}/users/{$this->user->id}", [], $this->headers)
        ->assertNoContent();

    $this->assertDatabaseMissing('inbox_users', [
        'inbox_id' => $this->inbox->id,
        'user_id' => $this->user->id,
    ]);
});

test('non-admin cannot remove user from inbox', function () {
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $otherUser = User::factory()->create();
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $otherUser->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/inboxes/{$this->inbox->id}/users/{$otherUser->id}", [], $this->headers)
        ->assertForbidden();
});

test('removing non-existent membership returns 204', function () {
    $newUser = User::factory()->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/inboxes/{$this->inbox->id}/users/{$newUser->id}", [], $this->headers)
        ->assertNoContent();
});
