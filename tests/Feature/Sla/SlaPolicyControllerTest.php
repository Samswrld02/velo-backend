<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\SlaPolicy;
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
    $this->getJson('/api/v1/sla-policies', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/sla-policies')
        ->assertStatus(422);
});

test('non-member organization returns 403', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/sla-policies', ['X-Organization-Id' => $otherOrg->id])
        ->assertForbidden();
});

// --- Index ---

test('index returns only current org policies', function () {
    SlaPolicy::factory()->count(2)->create(['organization_id' => $this->org->id]);
    SlaPolicy::factory()->create(); // other org

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/sla-policies', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2);
});

// --- Show ---

test('show returns single policy', function () {
    $policy = SlaPolicy::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/sla-policies/{$policy->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $policy->id)
        ->assertJsonStructure([
            'id',
            'organization_id',
            'name',
            'response_time_hours',
            'resolution_time_hours',
            'priority_overrides',
            'is_active',
            'created_at',
            'updated_at',
        ]);
});

test('show returns 404 for cross-org policy', function () {
    $otherPolicy = SlaPolicy::factory()->create();

    $this->actingAs($this->user)
        ->getJson("/api/v1/sla-policies/{$otherPolicy->id}", $this->headers)
        ->assertNotFound();
});

// --- Store ---

test('admin can create sla policy', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $response = $this->actingAs($admin)
        ->postJson('/api/v1/sla-policies', [
            'name' => 'Standard SLA',
            'response_time_hours' => 8,
            'resolution_time_hours' => 48,
            'is_active' => true,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'Standard SLA')
        ->assertJsonPath('organization_id', $this->org->id)
        ->assertJsonPath('resolution_time_hours', 48);
});

test('store validates required name', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $this->actingAs($admin)
        ->postJson('/api/v1/sla-policies', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

test('store accepts priority_overrides', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $overrides = [
        'critical' => ['resolution_time_hours' => 4, 'response_time_hours' => 1],
        'high' => ['resolution_time_hours' => 24, 'response_time_hours' => 4],
    ];

    $response = $this->actingAs($admin)
        ->postJson('/api/v1/sla-policies', [
            'name' => 'Priority SLA',
            'resolution_time_hours' => 48,
            'priority_overrides' => $overrides,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('priority_overrides.critical.resolution_time_hours', 4);
});

// --- Update ---

test('admin can update sla policy', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $policy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Old Name',
    ]);

    $response = $this->actingAs($admin)
        ->patchJson("/api/v1/sla-policies/{$policy->id}", [
            'name' => 'New Name',
            'resolution_time_hours' => 72,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'New Name')
        ->assertJsonPath('resolution_time_hours', 72);
});

test('update returns 404 for cross-org policy', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $otherPolicy = SlaPolicy::factory()->create();

    $this->actingAs($admin)
        ->patchJson("/api/v1/sla-policies/{$otherPolicy->id}", [
            'name' => 'Hack',
        ], $this->headers)
        ->assertNotFound();
});

// --- Destroy ---

test('admin can delete sla policy', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $policy = SlaPolicy::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($admin)
        ->deleteJson("/api/v1/sla-policies/{$policy->id}", [], $this->headers)
        ->assertNoContent();

    expect(SlaPolicy::withoutGlobalScopes()->find($policy->id))->toBeNull();
});

test('destroy returns 404 for cross-org policy', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $otherPolicy = SlaPolicy::factory()->create();

    $this->actingAs($admin)
        ->deleteJson("/api/v1/sla-policies/{$otherPolicy->id}", [], $this->headers)
        ->assertNotFound();
});

// --- Non-admin Authorization ---

test('non-admin user cannot create sla policy', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/sla-policies', [
            'name' => 'Test SLA',
            'resolution_time_hours' => 48,
        ], $this->headers)
        ->assertForbidden();
});

test('non-admin user cannot update sla policy', function () {
    $policy = SlaPolicy::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/sla-policies/{$policy->id}", [
            'name' => 'Updated',
        ], $this->headers)
        ->assertForbidden();
});

test('non-admin user cannot delete sla policy', function () {
    $policy = SlaPolicy::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/sla-policies/{$policy->id}", [], $this->headers)
        ->assertForbidden();
});
