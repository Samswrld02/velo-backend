<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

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
    $this->getJson('/api/v1/admin/organizations', $this->headers)
        ->assertUnauthorized();
});

test('non-admin users get 403 on index', function () {
    $this->actingAs($this->regularUser)
        ->getJson('/api/v1/admin/organizations', $this->headers)
        ->assertForbidden();
});

test('non-admin users get 403 on store', function () {
    $this->actingAs($this->regularUser)
        ->postJson('/api/v1/admin/organizations', ['name' => 'New Org'], $this->headers)
        ->assertForbidden();
});

// --- Index ---

test('index returns all organizations for admin', function () {
    $otherOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/organizations', $this->headers);

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(2);
});

test('index returns paginated results', function () {
    Organization::factory()->count(5)->create();

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/organizations?per_page=3', $this->headers);

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(3);
    expect($response->json('meta.total'))->toBe(6); // 5 + the one from beforeEach
});

// --- Store ---

test('store creates a new organization', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/organizations', [
            'name' => 'Test Organisatie',
            'email' => 'info@test.nl',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('name', 'Test Organisatie')
        ->assertJsonPath('email', 'info@test.nl');

    $this->assertDatabaseHas('organizations', ['name' => 'Test Organisatie']);
});

test('store sets default brand_colors when not provided', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/organizations', [
            'name' => 'Defaults Org',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('brand_colors.primary', '#4acd81')
        ->assertJsonPath('brand_colors.secondary', '#1A1F2C');
});

test('store validates required name', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/organizations', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('store writes security audit log', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/organizations', [
            'name' => 'Audited Org',
        ], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.organization.created',
        'resource_type' => 'organization',
    ]);
});

// --- Show ---

test('show returns any organization for admin', function () {
    $otherOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/organizations/{$otherOrg->id}", $this->headers);

    $response->assertOk()
        ->assertJsonPath('id', $otherOrg->id);
});

// --- Update ---

test('update modifies organization', function () {
    $targetOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/organizations/{$targetOrg->id}", [
            'name' => 'Bijgewerkt',
            'phone' => '+31612345678',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Bijgewerkt')
        ->assertJsonPath('phone', '+31612345678');

    $this->assertDatabaseHas('organizations', [
        'id' => $targetOrg->id,
        'name' => 'Bijgewerkt',
    ]);
});

test('update writes security audit log', function () {
    $targetOrg = Organization::factory()->create();

    $this->actingAs($this->admin)
        ->putJson("/api/v1/admin/organizations/{$targetOrg->id}", [
            'name' => 'Updated',
        ], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.organization.updated',
        'resource_type' => 'organization',
        'resource_id' => $targetOrg->id,
    ]);
});

// --- Destroy ---

test('destroy deletes empty organization', function () {
    $emptyOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$emptyOrg->id}", [], $this->headers);

    $response->assertNoContent();
    $this->assertDatabaseMissing('organizations', ['id' => $emptyOrg->id]);
});

test('destroy returns 422 when organization has users', function () {
    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$this->org->id}", [], $this->headers);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'Organisatie kan niet worden verwijderd omdat er nog gebruikers of tickets aan zijn gekoppeld.');

    $this->assertDatabaseHas('organizations', ['id' => $this->org->id]);
});

test('destroy returns 422 when organization has tickets', function () {
    $emptyOrg = Organization::factory()->create();
    $inbox = Inbox::factory()->create(['organization_id' => $emptyOrg->id]);
    $contact = Contact::factory()->create(['organization_id' => $emptyOrg->id]);
    Ticket::factory()->create([
        'organization_id' => $emptyOrg->id,
        'inbox_id' => $inbox->id,
        'requester_id' => $contact->id,
    ]);

    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$emptyOrg->id}", [], $this->headers);

    $response->assertStatus(422)
        ->assertJsonPath('message', 'Organisatie kan niet worden verwijderd omdat er nog gebruikers of tickets aan zijn gekoppeld.');

    $this->assertDatabaseHas('organizations', ['id' => $emptyOrg->id]);
});

test('destroy writes security audit log', function () {
    $emptyOrg = Organization::factory()->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$emptyOrg->id}", [], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.organization.deleted',
        'resource_type' => 'organization',
    ]);
});

// --- Upload Logo ---

test('upload logo stores file and writes audit log', function () {
    Storage::fake('public');
    $targetOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/organizations/{$targetOrg->id}/logo", [
            'logo' => UploadedFile::fake()->image('logo.png', 100, 100),
        ], $this->headers);

    $response->assertOk();
    expect($response->json('logo_url'))->toContain('/storage/logos/');

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.organization.logo_uploaded',
        'resource_id' => $targetOrg->id,
    ]);
});

// --- Add User ---

test('addUser creates organization membership', function () {
    $newUser = User::factory()->create();
    $targetOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/organizations/{$targetOrg->id}/users", [
            'user_id' => $newUser->id,
        ], $this->headers);

    $response->assertCreated();

    $this->assertDatabaseHas('organization_users', [
        'organization_id' => $targetOrg->id,
        'user_id' => $newUser->id,
    ]);
});

test('addUser is idempotent', function () {
    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/organizations/{$this->org->id}/users", [
            'user_id' => $this->regularUser->id,
        ], $this->headers);

    $response->assertCreated();

    // Should still have exactly one membership row
    expect(OrganizationUser::where('organization_id', $this->org->id)
        ->where('user_id', $this->regularUser->id)
        ->count()
    )->toBe(1);
});

test('addUser validates user_id exists', function () {
    $targetOrg = Organization::factory()->create();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/organizations/{$targetOrg->id}/users", [
            'user_id' => 'non-existent-uuid',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['user_id']);
});

test('addUser writes security audit log', function () {
    $newUser = User::factory()->create();
    $targetOrg = Organization::factory()->create();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/organizations/{$targetOrg->id}/users", [
            'user_id' => $newUser->id,
        ], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.organization.user_added',
        'resource_id' => $targetOrg->id,
    ]);
});

// --- Remove User ---

test('removeUser deletes organization membership', function () {
    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$this->org->id}/users/{$this->regularUser->id}", [], $this->headers);

    $response->assertNoContent();

    $this->assertDatabaseMissing('organization_users', [
        'organization_id' => $this->org->id,
        'user_id' => $this->regularUser->id,
    ]);
});

test('removeUser no-ops when membership does not exist', function () {
    $newUser = User::factory()->create();
    $targetOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$targetOrg->id}/users/{$newUser->id}", [], $this->headers);

    $response->assertNoContent();
});

test('removeUser writes security audit log', function () {
    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/organizations/{$this->org->id}/users/{$this->regularUser->id}", [], $this->headers);

    $this->assertDatabaseHas('security_audit_log', [
        'user_id' => $this->admin->id,
        'action' => 'admin.organization.user_removed',
        'resource_id' => $this->org->id,
    ]);
});

// --- List Users ---

test('listUsers returns 401 for unauthenticated requests', function () {
    $this->getJson("/api/v1/admin/organizations/{$this->org->id}/users", $this->headers)
        ->assertUnauthorized();
});

test('listUsers returns 403 for non-admin users', function () {
    $this->actingAs($this->regularUser)
        ->getJson("/api/v1/admin/organizations/{$this->org->id}/users", $this->headers)
        ->assertForbidden();
});

test('listUsers returns members of the specified organization', function () {
    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/organizations/{$this->org->id}/users", $this->headers);

    $response->assertOk();
    expect($response->json())->toHaveCount(2);
});

test('listUsers includes is_admin field from roles', function () {
    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/organizations/{$this->org->id}/users", $this->headers);

    $response->assertOk();

    $adminEntry = collect($response->json())->firstWhere('id', $this->admin->id);
    expect($adminEntry['is_admin'])->toBeTrue();

    $userEntry = collect($response->json())->firstWhere('id', $this->regularUser->id);
    expect($userEntry['is_admin'])->toBeFalse();
});

test('listUsers returns only members of the specified organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $otherOrg->id, 'user_id' => $otherUser->id]);

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/organizations/{$this->org->id}/users", $this->headers);

    $response->assertOk();
    $ids = collect($response->json())->pluck('id');
    expect($ids)->not->toContain($otherUser->id);
});

test('listUsers returns empty array for organization with no members', function () {
    $emptyOrg = Organization::factory()->create();

    $response = $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/organizations/{$emptyOrg->id}/users", $this->headers);

    $response->assertOk();
    expect($response->json())->toBeEmpty();
});

test('listUsers returns 404 for non-existent organization', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/organizations/non-existent-id/users', $this->headers)
        ->assertNotFound();
});
