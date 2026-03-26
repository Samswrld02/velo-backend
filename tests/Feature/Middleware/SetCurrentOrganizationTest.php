<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');

    Route::middleware(['auth:sanctum', 'org'])->get('/test/org-route', function () {
        return response()->json([
            'org_id' => app('current_organization_id'),
        ]);
    });
});

test('it returns 422 when X-Organization-Id header is missing', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/test/org-route')
        ->assertStatus(422)
        ->assertJsonPath('message', 'Organisatie-header vereist.')
        ->assertJsonPath('code', 'ORG_HEADER_REQUIRED');
});

test('it returns 403 when user is not a member of the organization', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::User]);

    $this->actingAs($user)
        ->getJson('/test/org-route', ['X-Organization-Id' => $org->id])
        ->assertForbidden()
        ->assertJsonPath('message', 'Geen lid van deze organisatie.')
        ->assertJsonPath('code', 'ORG_MEMBERSHIP_REQUIRED');
});

test('it passes through for organization members', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $org->id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/test/org-route', ['X-Organization-Id' => $org->id])
        ->assertOk()
        ->assertJsonPath('org_id', $org->id);
});

test('it passes through for admin users even without org membership', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    UserRole::create(['user_id' => $user->id, 'role' => AppRole::Admin]);

    $this->actingAs($user)
        ->getJson('/test/org-route', ['X-Organization-Id' => $org->id])
        ->assertOk()
        ->assertJsonPath('org_id', $org->id);
});

test('it binds current_organization_id in the container', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $org->id, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/test/org-route', ['X-Organization-Id' => $org->id])
        ->assertOk();

    expect(app()->bound('current_organization_id'))->toBeTrue();
});
