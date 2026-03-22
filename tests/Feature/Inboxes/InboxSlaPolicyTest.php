<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\SlaPolicy;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

test('admin can create inbox with sla_policy_id', function () {
    $policy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'is_active' => true,
    ]);

    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [
            'name' => 'SLA Inbox',
            'email_address' => 'sla@example.com',
            'connection_type' => 'dns',
            'sla_policy_id' => $policy->id,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('sla_policy_id', $policy->id);

    $this->assertDatabaseHas('inboxes', [
        'email_address' => 'sla@example.com',
        'sla_policy_id' => $policy->id,
    ]);
});

test('admin can create inbox without sla_policy_id', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [
            'name' => 'No SLA Inbox',
            'email_address' => 'nosla@example.com',
            'connection_type' => 'dns',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('sla_policy_id', null);
});

test('admin can update inbox sla_policy_id', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $policy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'is_active' => true,
    ]);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$inbox->id}", [
            'sla_policy_id' => $policy->id,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('sla_policy_id', $policy->id);
});

test('admin can clear inbox sla_policy_id by setting null', function () {
    $policy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'is_active' => true,
    ]);

    $inbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'sla_policy_id' => $policy->id,
    ]);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$inbox->id}", [
            'sla_policy_id' => null,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('sla_policy_id', null);
});

test('store rejects sla_policy_id from another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherPolicy = SlaPolicy::factory()->create([
        'organization_id' => $otherOrg->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/inboxes', [
            'name' => 'Cross Org',
            'email_address' => 'cross@example.com',
            'connection_type' => 'dns',
            'sla_policy_id' => $otherPolicy->id,
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sla_policy_id']);
});

test('update rejects sla_policy_id from another organization', function () {
    $inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);

    $otherOrg = Organization::factory()->create();
    $otherPolicy = SlaPolicy::factory()->create([
        'organization_id' => $otherOrg->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/inboxes/{$inbox->id}", [
            'sla_policy_id' => $otherPolicy->id,
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sla_policy_id']);
});

test('index response includes sla_policy_id', function () {
    $policy = SlaPolicy::factory()->create([
        'organization_id' => $this->org->id,
        'is_active' => true,
    ]);

    Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'sla_policy_id' => $policy->id,
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/inboxes', $this->headers);

    $response->assertOk()
        ->assertJsonPath('data.0.sla_policy_id', $policy->id);
});
