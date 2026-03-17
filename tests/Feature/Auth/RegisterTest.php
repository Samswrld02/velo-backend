<?php

use App\Enums\AppRole;
use App\Models\User;
use App\Models\UserRole;

test('it creates a user with user role on registration', function () {
    $response = $this->postJson('/api/v1/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'securepassword',
    ]);

    $response->assertStatus(201);

    $user = User::where('email', 'test@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('Test User');

    $role = UserRole::where('user_id', $user->id)->first();
    expect($role)->not->toBeNull()
        ->and($role->role)->toBe(AppRole::User);
});

test('it returns 422 for duplicate email', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $response = $this->postJson('/api/v1/register', [
        'name' => 'Another User',
        'email' => 'taken@example.com',
        'password' => 'securepassword',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('it returns 422 for short password', function () {
    $response = $this->postJson('/api/v1/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'short',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
});

test('it returns 422 for missing fields', function () {
    $response = $this->postJson('/api/v1/register', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'password']);
});
