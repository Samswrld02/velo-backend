<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->regularUser = User::factory()->create();
    UserRole::create(['user_id' => $this->regularUser->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->regularUser->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

test('destroy soft-deletes user and deactivates them', function () {
    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/users/{$this->regularUser->id}", [], $this->headers)
        ->assertNoContent();

    // Not visible via normal query
    expect(User::find($this->regularUser->id))->toBeNull();

    // Still exists with deleted_at set
    $trashed = User::withTrashed()->find($this->regularUser->id);
    expect($trashed)->not->toBeNull();
    expect($trashed->deleted_at)->not->toBeNull();
    expect($trashed->active)->toBeFalse();
});

test('destroy prevents admin from deleting themselves', function () {
    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/users/{$this->admin->id}", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'U kunt uw eigen account niet verwijderen.');

    expect(User::find($this->admin->id))->not->toBeNull();
});

test('destroy writes security audit log', function () {
    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/users/{$this->regularUser->id}", [], $this->headers)
        ->assertNoContent();

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.user.deleted',
        'resource_type' => 'user',
        'resource_id' => $this->regularUser->id,
    ]);
});

test('soft-deleted user is excluded from index', function () {
    $this->regularUser->delete();

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users', $this->headers);

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->not->toContain($this->regularUser->id);
});

test('restore restores a soft-deleted user and reactivates them', function () {
    $this->regularUser->update(['active' => false]);
    $this->regularUser->delete();

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->regularUser->id}/restore", [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $this->regularUser->id)
        ->assertJsonPath('active', true)
        ->assertJsonPath('deleted_at', null);

    expect(User::find($this->regularUser->id))->not->toBeNull();
    expect(User::find($this->regularUser->id)->active)->toBeTrue();
});

test('restore writes security audit log', function () {
    $this->regularUser->delete();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->regularUser->id}/restore", [], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.user.restored',
        'resource_type' => 'user',
        'resource_id' => $this->regularUser->id,
    ]);
});

test('restore returns 404 for non-existent user', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/users/00000000-0000-0000-0000-000000000000/restore', [], $this->headers)
        ->assertNotFound();
});

test('non-admin cannot restore a user', function () {
    $this->regularUser->delete();

    $otherUser = User::factory()->create();
    UserRole::create(['user_id' => $otherUser->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    $this->actingAs($otherUser)
        ->postJson("/api/v1/admin/users/{$this->regularUser->id}/restore", [], $this->headers)
        ->assertForbidden();
});

test('restore returns 422 for a user that is not soft-deleted', function () {
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->regularUser->id}/restore", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Deze gebruiker is niet verwijderd.');
});

test('restore returns 422 for a suspended but not deleted user and does not reactivate', function () {
    $this->regularUser->update(['active' => false]);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->regularUser->id}/restore", [], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Deze gebruiker is niet verwijderd.');

    // Ensure the user was NOT reactivated
    expect($this->regularUser->fresh()->active)->toBeFalse();
});

test('deleted_at is included in user resource response', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users', $this->headers);

    $response->assertOk();
    $adminData = collect($response->json('data'))->firstWhere('id', $this->admin->id);
    expect($adminData)->toHaveKey('deleted_at');
    expect($adminData['deleted_at'])->toBeNull();
});
