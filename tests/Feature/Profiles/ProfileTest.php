<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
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

test('index requires authentication', function () {
    $this->getJson('/api/v1/profiles', $this->headers)
        ->assertUnauthorized();
});

test('index requires org header', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/profiles')
        ->assertStatus(422);
});

// --- Index ---

test('index returns users in the current organization', function () {
    $otherUser = User::factory()->create();
    UserRole::create(['user_id' => $otherUser->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/profiles', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2);
});

test('index does not return users from other organizations', function () {
    $otherOrg = Organization::factory()->create();
    $otherUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $otherOrg->id, 'user_id' => $otherUser->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/profiles', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $this->user->id);
});

test('index returns is_admin flag correctly', function () {
    $adminUser = User::factory()->create();
    UserRole::create(['user_id' => $adminUser->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $adminUser->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/profiles', $this->headers);

    $response->assertOk();
    $data = $response->json();
    $admin = collect($data)->firstWhere('id', $adminUser->id);
    $regular = collect($data)->firstWhere('id', $this->user->id);

    expect($admin['is_admin'])->toBeTrue();
    expect($regular['is_admin'])->toBeFalse();
});

test('index returns correct user fields', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/profiles', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            ['id', 'email', 'name', 'is_admin', 'email_signature', 'preferences', 'created_at', 'updated_at'],
        ]);
});

// --- Update ---

test('update changes own profile fields', function () {
    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/profiles/{$this->user->id}", [
            'name' => 'Updated Name',
            'email_signature' => '<p>Met vriendelijke groet</p>',
            'preferences' => ['theme' => 'dark'],
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Updated Name')
        ->assertJsonPath('email_signature', '<p>Met vriendelijke groet</p>')
        ->assertJsonPath('preferences.theme', 'dark');

    $this->assertDatabaseHas('users', [
        'id' => $this->user->id,
        'name' => 'Updated Name',
    ]);
});

test('update returns 403 when updating another user', function () {
    $otherUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/profiles/{$otherUser->id}", [
            'name' => 'Hacked Name',
        ], $this->headers)
        ->assertForbidden();
});

test('update does not allow changing email', function () {
    $originalEmail = $this->user->email;

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/profiles/{$this->user->id}", [
            'email' => 'newemail@example.com',
            'name' => 'Still Me',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Still Me')
        ->assertJsonPath('email', $originalEmail);
});

test('update validates name is required when provided', function () {
    $this->actingAs($this->user)
        ->patchJson("/api/v1/profiles/{$this->user->id}", [
            'name' => '',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('update validates email_signature max length', function () {
    $this->actingAs($this->user)
        ->patchJson("/api/v1/profiles/{$this->user->id}", [
            'email_signature' => str_repeat('a', 5001),
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email_signature']);
});
