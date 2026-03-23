<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->regularUser = User::factory()->create();
    UserRole::create(['user_id' => $this->regularUser->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->regularUser->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Authentication & Authorization ---

test('unauthenticated requests return 401', function () {
    $this->getJson('/api/v1/admin/users', $this->headers)
        ->assertUnauthorized();
});

test('non-admin users get 403 on index', function () {
    $this->actingAs($this->regularUser)
        ->getJson('/api/v1/admin/users', $this->headers)
        ->assertForbidden();
});

test('non-admin users get 403 on store', function () {
    $this->actingAs($this->regularUser)
        ->postJson('/api/v1/admin/users', [
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'password123',
        ], $this->headers)
        ->assertForbidden();
});

// --- Index ---

test('index returns all users with roles for admin', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users', $this->headers);

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(2);

    // Verify response includes is_admin and active fields
    $adminData = collect($response->json('data'))->firstWhere('id', $this->admin->id);
    expect($adminData['is_admin'])->toBeTrue();
    expect($adminData['active'])->toBeTrue();

    $userData = collect($response->json('data'))->firstWhere('id', $this->regularUser->id);
    expect($userData['is_admin'])->toBeFalse();
    expect($userData['active'])->toBeTrue();
});

test('index returns paginated results', function () {
    User::factory()->count(5)->create();

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users?per_page=3', $this->headers);

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(3);
    expect($response->json('meta.total'))->toBe(7); // 5 + admin + regularUser
});

// --- Search filter ---

test('index filters users by name with filter[search]', function () {
    $matchingUser = User::factory()->create(['name' => 'Zoekbaar Persoon', 'email' => 'zoek@example.com']);
    User::factory()->create(['name' => 'Andere Gebruiker', 'email' => 'ander@example.com']);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users?filter[search]=Zoekbaar', $this->headers);

    $response->assertOk();

    $names = collect($response->json('data'))->pluck('name');
    expect($names)->toContain('Zoekbaar Persoon');
    expect($names)->not->toContain('Andere Gebruiker');
});

test('index filters users by email with filter[search]', function () {
    $matchingUser = User::factory()->create(['name' => 'Email Match', 'email' => 'specifiek-adres@example.com']);
    User::factory()->create(['name' => 'Geen Match', 'email' => 'anders@example.com']);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users?filter[search]=specifiek-adres', $this->headers);

    $response->assertOk();

    $emails = collect($response->json('data'))->pluck('email');
    expect($emails)->toContain('specifiek-adres@example.com');
    expect($emails)->not->toContain('anders@example.com');
});

test('index search handles SQL special characters safely', function () {
    User::factory()->create(['name' => '100% Korting', 'email' => 'korting@example.com']);
    User::factory()->create(['name' => 'Under_score', 'email' => 'under@example.com']);

    // Searching for literal % should not match everything
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users?filter[search]=100%25', $this->headers);

    $response->assertOk();

    $names = collect($response->json('data'))->pluck('name');
    expect($names)->toContain('100% Korting');

    // Searching for literal _ should not act as single-char wildcard
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users?filter[search]=Under_score', $this->headers);

    $response->assertOk();

    $names = collect($response->json('data'))->pluck('name');
    expect($names)->toContain('Under_score');
});

test('index returns all users when no search filter is applied', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/users', $this->headers);

    $response->assertOk();
    // At minimum, the admin and regularUser created in beforeEach
    expect(count($response->json('data')))->toBeGreaterThanOrEqual(2);
});

// --- Store ---

test('store creates a new user', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Nieuwe Gebruiker',
            'email' => 'nieuw@example.com',
            'password' => 'wachtwoord123',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'Nieuwe Gebruiker')
        ->assertJsonPath('email', 'nieuw@example.com')
        ->assertJsonPath('active', true);

    $this->assertDatabaseHas('users', ['email' => 'nieuw@example.com']);
});

test('store creates user with admin role', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Admin User',
            'email' => 'admin-new@example.com',
            'password' => 'wachtwoord123',
            'role' => 'admin',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('is_admin', true);

    $createdUser = User::where('email', 'admin-new@example.com')->first();
    expect($createdUser->isAdmin())->toBeTrue();
});

test('store validates unique email', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Duplicate',
            'email' => $this->regularUser->email,
            'password' => 'wachtwoord123',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('store validates password minimum length', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Short Pass',
            'email' => 'short@example.com',
            'password' => 'kort',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
});

test('store writes security audit log', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/users', [
            'name' => 'Audited User',
            'email' => 'audited@example.com',
            'password' => 'wachtwoord123',
        ], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.user.created',
        'resource_type' => 'user',
    ]);
});

// --- Update ---

test('update modifies user profile fields', function () {
    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$this->regularUser->id}", [
            'name' => 'Bijgewerkte Naam',
            'email_signature' => 'Met vriendelijke groet',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Bijgewerkte Naam')
        ->assertJsonPath('email_signature', 'Met vriendelijke groet');
});

test('update changes role from user to admin', function () {
    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$this->regularUser->id}", [
            'role' => 'admin',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_admin', true);

    expect($this->regularUser->fresh()->isAdmin())->toBeTrue();
});

test('update changes role from admin to user', function () {
    $otherAdmin = User::factory()->create();
    UserRole::create(['user_id' => $otherAdmin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherAdmin->id]);

    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$otherAdmin->id}", [
            'role' => 'user',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_admin', false);

    expect($otherAdmin->fresh()->isAdmin())->toBeFalse();
});

test('update removes role when set to null', function () {
    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$this->regularUser->id}", [
            'role' => null,
        ], $this->headers);

    $response->assertOk();
    expect(UserRole::where('user_id', $this->regularUser->id)->count())->toBe(0);
});

test('update deactivates user via active false', function () {
    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$this->regularUser->id}", [
            'active' => false,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('active', false);

    expect($this->regularUser->fresh()->active)->toBeFalse();

    $this->assertDatabaseHas('security_audit_log', [
        'action' => 'admin.user.deactivated',
        'resource_id' => $this->regularUser->id,
    ]);
});

test('update prevents admin from deactivating themselves', function () {
    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$this->admin->id}", [
            'active' => false,
        ], $this->headers);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'U kunt uw eigen account niet deactiveren.');

    expect($this->admin->fresh()->active)->toBeTrue();
});

test('update writes security audit log', function () {
    $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/users/{$this->regularUser->id}", [
            'name' => 'Updated',
        ], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.user.updated',
        'resource_type' => 'user',
        'resource_id' => $this->regularUser->id,
    ]);
});

// --- Destroy ---

test('destroy soft-deletes and deactivates user', function () {
    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/users/{$this->regularUser->id}", [], $this->headers);

    $response->assertNoContent();

    $trashed = User::withTrashed()->find($this->regularUser->id);
    expect($trashed->active)->toBeFalse();
    expect($trashed->deleted_at)->not->toBeNull();

    $this->assertDatabaseHas('security_audit_log', [
        'action' => 'admin.user.deleted',
        'resource_id' => $this->regularUser->id,
    ]);
});

test('destroy prevents admin from deleting themselves', function () {
    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/users/{$this->admin->id}", [], $this->headers);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'U kunt uw eigen account niet verwijderen.');

    expect($this->admin->fresh()->active)->toBeTrue();
});

test('destroy does not hard-delete the user', function () {
    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/users/{$this->regularUser->id}", [], $this->headers);

    $this->assertDatabaseHas('users', ['id' => $this->regularUser->id]);
});
