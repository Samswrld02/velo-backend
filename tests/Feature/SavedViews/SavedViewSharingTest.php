<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\SavedView;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Share ---

test('owner can share their saved view', function () {
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/saved-views/{$view->id}/share", [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_shared', true);

    expect($view->fresh()->is_shared)->toBeTrue();
});

test('non-owner cannot share another user view', function () {
    $otherUser = User::factory()->create();
    $view = SavedView::factory()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/saved-views/{$view->id}/share", [], $this->headers)
        ->assertForbidden();
});

// --- Unshare ---

test('owner can unshare their saved view', function () {
    $view = SavedView::factory()->shared()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $response = $this->actingAs($this->user)
        ->deleteJson("/api/v1/saved-views/{$view->id}/share", [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_shared', false);

    expect($view->fresh()->is_shared)->toBeFalse();
});

test('non-owner cannot unshare another user view', function () {
    $otherUser = User::factory()->create();
    $view = SavedView::factory()->shared()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/saved-views/{$view->id}/share", [], $this->headers)
        ->assertForbidden();
});

test('admin can unshare a view they did not create', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $view = SavedView::factory()->shared()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($admin)
        ->deleteJson("/api/v1/saved-views/{$view->id}/share", [], $this->headers)
        ->assertOk()
        ->assertJsonPath('is_shared', false);
});

// --- Shared Index ---

test('shared index returns only shared views from other users', function () {
    $otherUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    // Shared view by other user — should appear
    SavedView::factory()->shared()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
        'name' => 'Team View',
    ]);

    // Own shared view — should NOT appear
    SavedView::factory()->shared()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'name' => 'My Shared View',
    ]);

    // Non-shared view by other user — should NOT appear
    SavedView::factory()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
        'name' => 'Private View',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/shared-views', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.name', 'Team View');
});

test('shared index includes creator_name', function () {
    $otherUser = User::factory()->create(['name' => 'Jan de Vries']);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    SavedView::factory()->shared()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/shared-views', $this->headers);

    $response->assertOk()
        ->assertJsonPath('0.creator_name', 'Jan de Vries');
});

test('shared index is org-scoped', function () {
    $otherOrg = Organization::factory()->create();
    $otherUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $otherOrg->id, 'user_id' => $otherUser->id]);

    // Shared view in other org — must NOT appear
    SavedView::factory()->shared()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $otherOrg->id,
        'name' => 'Other Org View',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/shared-views', $this->headers);

    $response->assertOk()
        ->assertJsonCount(0);
});

test('share returns 404 for cross-org view', function () {
    $otherOrg = Organization::factory()->create();
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $otherOrg->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/saved-views/{$view->id}/share", [], $this->headers)
        ->assertNotFound();
});
