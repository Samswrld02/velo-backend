<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');
});

test('validation errors include VALIDATION_ERROR code', function () {
    $response = $this->postJson('/api/v1/login', []);

    $response->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['message', 'code', 'errors']);
});

test('model not found errors include RESOURCE_NOT_FOUND code', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $org->id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/api/v1/tickets/00000000-0000-0000-0000-000000000000', ['X-Organization-Id' => $org->id])
        ->assertNotFound()
        ->assertJsonPath('code', 'RESOURCE_NOT_FOUND');
});

test('authorization errors include FORBIDDEN code', function () {
    Route::middleware(['auth:sanctum', 'org'])->get('/test/forbidden-route', function () {
        throw new AuthorizationException;
    });

    $user = User::factory()->create();
    $org = Organization::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $org->id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/test/forbidden-route', ['X-Organization-Id' => $org->id])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

test('org header missing returns ORG_HEADER_REQUIRED code', function () {
    Route::middleware(['auth:sanctum', 'org'])->get('/test/org-error-code', function () {
        return response()->json(['ok' => true]);
    });

    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/test/org-error-code')
        ->assertStatus(422)
        ->assertJsonPath('code', 'ORG_HEADER_REQUIRED');
});

test('non-member returns ORG_MEMBERSHIP_REQUIRED code', function () {
    Route::middleware(['auth:sanctum', 'org'])->get('/test/org-membership-code', function () {
        return response()->json(['ok' => true]);
    });

    $user = User::factory()->create();
    $org = Organization::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);

    $this->actingAs($user)
        ->getJson('/test/org-membership-code', ['X-Organization-Id' => $org->id])
        ->assertForbidden()
        ->assertJsonPath('code', 'ORG_MEMBERSHIP_REQUIRED');
});

test('non-admin returns ADMIN_REQUIRED code', function () {
    Route::middleware(['auth:sanctum', 'admin'])->get('/test/admin-error-code', function () {
        return response()->json(['ok' => true]);
    });

    $user = User::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);

    $this->actingAs($user)
        ->getJson('/test/admin-error-code')
        ->assertForbidden()
        ->assertJsonPath('code', 'ADMIN_REQUIRED');
});

test('invalid login returns INVALID_CREDENTIALS code', function () {
    $user = User::factory()->create();

    $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

test('deactivated account returns ACCOUNT_DEACTIVATED code', function () {
    $user = User::factory()->create(['active' => false]);

    $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])
        ->assertForbidden()
        ->assertJsonPath('code', 'ACCOUNT_DEACTIVATED');
});

test('rate limited login returns RATE_LIMIT_EXCEEDED code', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);
    }

    $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])
        ->assertStatus(429)
        ->assertJsonPath('code', 'RATE_LIMIT_EXCEEDED');
});
