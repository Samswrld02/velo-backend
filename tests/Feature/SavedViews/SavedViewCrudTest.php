<?php

use App\Enums\AppRole;
use App\Models\Inbox;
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

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/saved-views', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/saved-views')
        ->assertStatus(422);
});

// --- Index ---

test('index returns only own saved views', function () {
    SavedView::factory()->count(2)->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $otherUser = User::factory()->create();
    SavedView::factory()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/saved-views', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2);
});

// --- Store ---

test('store creates saved view and returns 201', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'Mijn openstaande tickets',
            'filter_config' => [
                'status' => ['new', 'in_progress'],
                'priority' => ['high', 'critical'],
            ],
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'Mijn openstaande tickets')
        ->assertJsonPath('filter_config.status', ['new', 'in_progress'])
        ->assertJsonPath('filter_config.priority', ['high', 'critical'])
        ->assertJsonPath('user_id', $this->user->id)
        ->assertJsonPath('is_default', false);

    $this->assertDatabaseHas('saved_views', [
        'name' => 'Mijn openstaande tickets',
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);
});

test('store validates required name', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'filter_config' => ['status' => ['new']],
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('store validates required filter_config', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'Test View',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['filter_config']);
});

test('store rejects invalid status values in filter_config', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'Bad Status',
            'filter_config' => [
                'status' => ['invalid_status'],
            ],
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['filter_config.status.0']);
});

test('store rejects invalid priority values in filter_config', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'Bad Priority',
            'filter_config' => [
                'priority' => ['extreme'],
            ],
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['filter_config.priority.0']);
});

test('store rejects unknown filter_config keys', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'Unknown Keys',
            'filter_config' => [
                'status' => ['new'],
                'arbitrary_key' => 'value',
            ],
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['filter_config']);
});

test('store accepts minimal filter_config', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'All Tickets',
            'filter_config' => ['search' => 'test'],
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'All Tickets')
        ->assertJsonPath('filter_config.search', 'test');
});

test('store with is_default clears previous default for same context', function () {
    $existing = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'is_default' => true,
        'default_inbox_id' => null,
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'New Default',
            'filter_config' => ['status' => ['new']],
            'is_default' => true,
            'default_inbox_id' => null,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('is_default', true);

    expect($existing->fresh()->is_default)->toBeFalse();
});

test('store with is_default for inbox clears previous inbox default', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $existing = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'is_default' => true,
        'default_inbox_id' => $inbox->id,
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/saved-views', [
            'name' => 'New Inbox Default',
            'filter_config' => ['status' => ['new']],
            'is_default' => true,
            'default_inbox_id' => $inbox->id,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('is_default', true)
        ->assertJsonPath('default_inbox_id', $inbox->id);

    expect($existing->fresh()->is_default)->toBeFalse();
});

// --- Show ---

test('show returns own saved view', function () {
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/saved-views/{$view->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $view->id);
});

test('show returns 403 for other user view within same org', function () {
    $otherUser = User::factory()->create();
    $view = SavedView::factory()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/saved-views/{$view->id}", $this->headers)
        ->assertForbidden();
});

test('show returns 404 for cross-org view', function () {
    $otherOrg = Organization::factory()->create();
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $otherOrg->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/saved-views/{$view->id}", $this->headers)
        ->assertNotFound();
});

// --- Update ---

test('update changes saved view name', function () {
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'name' => 'Old Name',
    ]);

    $response = $this->actingAs($this->user)
        ->putJson("/api/v1/saved-views/{$view->id}", [
            'name' => 'New Name',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'New Name');
});

test('update changes filter_config', function () {
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'filter_config' => ['status' => ['new']],
    ]);

    $response = $this->actingAs($this->user)
        ->putJson("/api/v1/saved-views/{$view->id}", [
            'filter_config' => ['status' => ['in_progress', 'on_hold']],
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('filter_config.status', ['in_progress', 'on_hold']);
});

test('update setting is_default clears previous default', function () {
    $existing = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'is_default' => true,
        'default_inbox_id' => null,
    ]);

    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
        'is_default' => false,
    ]);

    $response = $this->actingAs($this->user)
        ->putJson("/api/v1/saved-views/{$view->id}", [
            'is_default' => true,
            'default_inbox_id' => null,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_default', true);

    expect($existing->fresh()->is_default)->toBeFalse();
});

test('update returns 403 for other user view', function () {
    $otherUser = User::factory()->create();
    $view = SavedView::factory()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($this->user)
        ->putJson("/api/v1/saved-views/{$view->id}", [
            'name' => 'Hacked',
        ], $this->headers)
        ->assertForbidden();
});

// --- Destroy ---

test('destroy deletes own saved view and returns 204', function () {
    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/saved-views/{$view->id}", [], $this->headers)
        ->assertNoContent();

    expect(SavedView::find($view->id))->toBeNull();
});

test('destroy returns 403 for other user view', function () {
    $otherUser = User::factory()->create();
    $view = SavedView::factory()->create([
        'user_id' => $otherUser->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/saved-views/{$view->id}", [], $this->headers)
        ->assertForbidden();
});

// --- Admin Bypass ---

test('admin can access any user saved view', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $view = SavedView::factory()->create([
        'user_id' => $this->user->id,
        'organization_id' => $this->org->id,
    ]);

    $this->actingAs($admin)
        ->getJson("/api/v1/saved-views/{$view->id}", $this->headers)
        ->assertOk();
});
