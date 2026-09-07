<?php

use App\Enums\AppRole;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- GET /organizations (outside org middleware) ---

test('index returns organizations the user belongs to', function () {
    $otherOrg = Organization::factory()->create();

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/organizations');

    $response->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $this->org->id);
});

test('index returns multiple organizations when user is member of several', function () {
    $secondOrg = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $secondOrg->id, 'user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/organizations');

    $response->assertOk()
        ->assertJsonCount(2);
});

test('index requires authentication', function () {
    $this->getJson('/api/v1/organizations')
        ->assertUnauthorized();
});

test('index does not require X-Organization-Id header', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/organizations');

    $response->assertOk();
});

test('index returns correct organization fields', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/organizations');

    $response->assertOk()
        ->assertJsonStructure([
            ['id', 'name', 'external_ref', 'phone', 'email', 'address', 'email_address',
                'logo_url', 'brand_colors', 'discord_critical_role_id',
                'default_email_template_id', 'created_at', 'updated_at'],
        ]);
});

test('index does not expose trello_api_token', function () {
    $this->org->update(['trello_api_token' => 'secret-token']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/organizations');

    $response->assertOk();
    $data = $response->json('0');
    expect($data)->not->toHaveKey('trello_api_token');
});

// --- PATCH /organizations/{organization} ---

test('update requires org middleware', function () {
    $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", ['name' => 'Updated'])
        ->assertStatus(422);
});

test('update returns 404 for non-member organization', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$otherOrg->id}", ['name' => 'Hacked'], $this->headers)
        ->assertNotFound();
});

test('update as regular user returns 403', function () {
    $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", ['name' => 'Updated'], $this->headers)
        ->assertForbidden();
});

test('update as admin succeeds', function () {
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", [
            'name' => 'Updated Name',
            'email' => 'new@example.com',
            'phone' => '+31612345678',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Updated Name')
        ->assertJsonPath('email', 'new@example.com')
        ->assertJsonPath('phone', '+31612345678');

    $this->assertDatabaseHas('organizations', [
        'id' => $this->org->id,
        'name' => 'Updated Name',
    ]);
});

test('update validates brand_colors hex format', function () {
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", [
            'brand_colors' => ['primary' => 'not-a-hex'],
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['brand_colors.primary']);
});

test('update sets signature_template as admin', function () {
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $template = '<p>{name} | {function} | {email} | {phone}</p>';
    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", [
            'signature_template' => $template,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('signature_template', $template);

    $this->assertDatabaseHas('organizations', [
        'id' => $this->org->id,
        'signature_template' => $template,
    ]);
});

test('update clears signature_template when set to null', function () {
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);
    $this->org->update(['signature_template' => '<p>Old template</p>']);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", [
            'signature_template' => null,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('signature_template', null);
});

test('index returns signature_template in organization response', function () {
    $this->org->update(['signature_template' => '<p>{name}</p>']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/organizations');

    $response->assertOk()
        ->assertJsonPath('0.signature_template', '<p>{name}</p>');
});

test('update accepts valid brand_colors', function () {
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/organizations/{$this->org->id}", [
            'brand_colors' => ['primary' => '#FF5733', 'secondary' => '#1A1F2C'],
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('brand_colors.primary', '#FF5733')
        ->assertJsonPath('brand_colors.secondary', '#1A1F2C');
});

// --- POST /organizations/{organization}/logo ---

test('logo upload requires authentication and org header', function () {
    Storage::fake('public');

    $this->postJson("/api/v1/organizations/{$this->org->id}/logo", [
        'logo' => UploadedFile::fake()->image('logo.png', 100, 100),
    ], $this->headers)
        ->assertUnauthorized();
});

test('logo upload as regular user returns 403', function () {
    Storage::fake('public');

    $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$this->org->id}/logo", [
            'logo' => UploadedFile::fake()->image('logo.png', 100, 100),
        ], $this->headers)
        ->assertForbidden();
});

test('logo upload rejects files over 5MB', function () {
    Storage::fake('public');
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$this->org->id}/logo", [
            'logo' => UploadedFile::fake()->image('huge.png')->size(6000),
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['logo']);
});

test('logo upload rejects non-image files', function () {
    Storage::fake('public');
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$this->org->id}/logo", [
            'logo' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['logo']);
});

test('logo upload stores file and returns updated logo_url', function () {
    Storage::fake('public');
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$this->org->id}/logo", [
            'logo' => UploadedFile::fake()->image('logo.png', 100, 100),
        ], $this->headers);

    $response->assertOk();
    expect($response->json('logo_url'))->toContain('/storage/logos/');
    Storage::disk('public')->assertExists('logos/'.basename($response->json('logo_url')));
});

test('logo upload deletes old logo when replacing', function () {
    Storage::fake('public');
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);

    // Upload first logo
    $firstResponse = $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$this->org->id}/logo", [
            'logo' => UploadedFile::fake()->image('first.png', 100, 100),
        ], $this->headers);

    $firstPath = 'logos/'.basename($firstResponse->json('logo_url'));
    Storage::disk('public')->assertExists($firstPath);

    // Upload second logo
    $secondResponse = $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$this->org->id}/logo", [
            'logo' => UploadedFile::fake()->image('second.png', 100, 100),
        ], $this->headers);

    $secondPath = 'logos/'.basename($secondResponse->json('logo_url'));
    Storage::disk('public')->assertExists($secondPath);
    Storage::disk('public')->assertMissing($firstPath);
});

test('logo upload returns 404 for non-member organization', function () {
    Storage::fake('public');
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->postJson("/api/v1/organizations/{$otherOrg->id}/logo", [
            'logo' => UploadedFile::fake()->image('logo.png', 100, 100),
        ], $this->headers)
        ->assertNotFound();
});
