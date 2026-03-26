<?php

use App\Enums\AppRole;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');
});

test('it logs in with valid credentials and returns user with is_admin flag', function () {
    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['user' => ['id', 'email', 'name', 'is_admin', 'email_signature', 'preferences', 'created_at', 'updated_at']])
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.is_admin', false);
});

test('it returns is_admin true for admin users', function () {
    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::Admin]);

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertOk()
        ->assertJsonPath('user.is_admin', true);
});

test('it returns 401 for invalid credentials', function () {
    $user = User::factory()->create();

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertUnauthorized()
        ->assertJsonPath('message', 'De inloggegevens zijn onjuist.')
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

test('it returns 403 for inactive user', function () {
    $user = User::factory()->create(['active' => false]);

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertForbidden()
        ->assertJsonPath('message', 'Uw account is gedeactiveerd.')
        ->assertJsonPath('code', 'ACCOUNT_DEACTIVATED');
});

test('it returns 422 for missing fields', function () {
    $response = $this->postJson('/api/v1/login', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password'])
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

test('it regenerates session on login', function () {
    $user = User::factory()->create();

    $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
});

test('it returns 429 after exceeding the login rate limit', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);
    }

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertStatus(429)
        ->assertJsonPath('message', 'Te veel inlogpogingen. Probeer het over een minuut opnieuw.')
        ->assertJsonPath('code', 'RATE_LIMIT_EXCEEDED');
});

test('it includes a Retry-After header in the 429 response', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);
    }

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertStatus(429)
        ->assertHeader('Retry-After');
});
