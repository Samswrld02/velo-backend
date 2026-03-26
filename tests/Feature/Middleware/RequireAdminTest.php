<?php

use App\Enums\AppRole;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');

    Route::middleware(['auth:sanctum', 'admin'])->get('/test/admin-route', function () {
        return response()->json(['ok' => true]);
    });
});

test('it returns 403 for non-admin users', function () {
    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);

    $this->actingAs($user)
        ->getJson('/test/admin-route')
        ->assertForbidden()
        ->assertJsonPath('message', 'Geen toegang.')
        ->assertJsonPath('code', 'ADMIN_REQUIRED');
});

test('it passes through for admin users', function () {
    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::Admin]);

    $this->actingAs($user)
        ->getJson('/test/admin-route')
        ->assertOk()
        ->assertJsonPath('ok', true);
});

test('it returns 403 for unauthenticated requests', function () {
    $this->getJson('/test/admin-route')
        ->assertUnauthorized();
});
