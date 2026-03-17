<?php

use App\Enums\AppRole;
use App\Models\User;
use App\Models\UserRole;

test('it returns authenticated user with is_admin flag', function () {
    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);

    $response = $this->actingAs($user)
        ->getJson('/api/v1/me');

    $response->assertOk()
        ->assertJsonStructure(['id', 'email', 'name', 'is_admin', 'email_signature', 'preferences', 'created_at', 'updated_at'])
        ->assertJsonPath('id', $user->id)
        ->assertJsonPath('is_admin', false);
});

test('it reflects admin role correctly', function () {
    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::Admin]);

    $response = $this->actingAs($user)
        ->getJson('/api/v1/me');

    $response->assertOk()
        ->assertJsonPath('is_admin', true);
});

test('it returns 401 when unauthenticated', function () {
    $this->getJson('/api/v1/me')
        ->assertUnauthorized();
});
