<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/contacts', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/contacts')
        ->assertStatus(422);
});

test('non-member organization returns 403', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/contacts', ['X-Organization-Id' => $otherOrg->id])
        ->assertForbidden();
});

// --- Index ---

test('index returns paginated contacts', function () {
    Contact::factory()->count(3)->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [['id', 'name', 'email', 'phone', 'company_name', 'is_flagged', 'priority', 'organization_id', 'created_at', 'updated_at']],
            'links',
            'meta',
        ])
        ->assertJsonCount(3, 'data');
});

test('index filters by is_flagged', function () {
    Contact::factory()->create(['organization_id' => $this->org->id, 'is_flagged' => false]);
    Contact::factory()->flagged()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts?filter[is_flagged]=1', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_flagged', true);
});

test('index filters by search on name', function () {
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jan de Vries']);
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Piet Bakker']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts?filter[search]=Jan', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Jan de Vries');
});

test('index filters by search on email', function () {
    Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'jan@example.com']);
    Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'piet@example.com']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts?filter[search]=jan@example', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('index filters by search on company_name', function () {
    Contact::factory()->create(['organization_id' => $this->org->id, 'company_name' => 'Acme Corp']);
    Contact::factory()->create(['organization_id' => $this->org->id, 'company_name' => 'Beta Inc']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts?filter[search]=Acme', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('index does not return contacts from other organizations', function () {
    Contact::factory()->create(['organization_id' => $this->org->id]);

    $otherOrg = Organization::factory()->create();
    Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('index sorts by name by default', function () {
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zebra']);
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Alpha']);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/contacts', $this->headers);

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['name'])->toBe('Alpha');
    expect($data[1]['name'])->toBe('Zebra');
});

// --- Show ---

test('show returns single contact with all fields', function () {
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'function_title' => 'Manager',
        'external_ref' => 'EXT-001',
        'locale' => 'nl-NL',
        'trello_board_id' => 'abc123',
        'trello_board_name' => 'Test Board',
        'trello_board_url' => 'https://trello.com/b/abc123',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/contacts/{$contact->id}", $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'id', 'name', 'email', 'phone', 'company_name', 'function_title',
            'locale', 'external_ref', 'priority', 'is_flagged',
            'trello_board_id', 'trello_board_name', 'trello_board_url',
            'organization_id', 'created_at', 'updated_at',
        ])
        ->assertJsonPath('id', $contact->id)
        ->assertJsonPath('function_title', 'Manager')
        ->assertJsonPath('external_ref', 'EXT-001')
        ->assertJsonPath('trello_board_id', 'abc123');
});

test('show returns 404 for contact in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/contacts/{$otherContact->id}", $this->headers)
        ->assertNotFound();
});

test('show returns 404 for nonexistent contact', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/contacts/00000000-0000-0000-0000-000000000000', $this->headers)
        ->assertNotFound();
});

// --- Store ---

test('store creates contact and returns 201', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'new@example.com',
            'name' => 'New Contact',
            'phone' => '+31612345678',
            'company_name' => 'Test BV',
            'function_title' => 'Developer',
            'priority' => 'high',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('email', 'new@example.com')
        ->assertJsonPath('name', 'New Contact')
        ->assertJsonPath('function_title', 'Developer')
        ->assertJsonPath('priority', 'high')
        ->assertJsonPath('organization_id', $this->org->id);

    $this->assertDatabaseHas('contacts', [
        'email' => 'new@example.com',
        'organization_id' => $this->org->id,
    ]);
});

test('store sets organization_id automatically', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'auto-org@example.com',
            'name' => 'Auto Org Test',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('organization_id', $this->org->id);
});

test('store validates required email', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'name' => 'No Email',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('store validates required name', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'test@example.com',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('store validates email format', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'not-an-email',
            'name' => 'Bad Email',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('store enforces unique email within organization', function () {
    Contact::factory()->create([
        'organization_id' => $this->org->id,
        'email' => 'duplicate@example.com',
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'duplicate@example.com',
            'name' => 'Duplicate',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('store allows same email in different organization', function () {
    $otherOrg = Organization::factory()->create();
    Contact::factory()->create([
        'organization_id' => $otherOrg->id,
        'email' => 'shared@example.com',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'shared@example.com',
            'name' => 'Shared Email Contact',
        ], $this->headers);

    $response->assertCreated();
});

test('store creates flagged contact', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'flagged@example.com',
            'name' => 'Flagged Contact',
            'is_flagged' => true,
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('is_flagged', true);
});

test('store validates priority enum values', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'priority@example.com',
            'name' => 'Priority Test',
            'priority' => 'extreme',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['priority']);
});

test('store accepts valid priority value', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/contacts', [
            'email' => 'highprio@example.com',
            'name' => 'High Priority Contact',
            'priority' => 'high',
        ], $this->headers);

    $response->assertCreated()
        ->assertJsonPath('priority', 'high');
});

// --- Update ---

test('update changes contact fields', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/contacts/{$contact->id}", [
            'name' => 'Updated Name',
            'company_name' => 'Updated Company',
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('name', 'Updated Name')
        ->assertJsonPath('company_name', 'Updated Company');
});

test('update ignores own email on unique check', function () {
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'email' => 'self@example.com',
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/contacts/{$contact->id}", [
            'email' => 'self@example.com',
            'name' => 'Same Email',
        ], $this->headers);

    $response->assertOk();
});

test('update enforces unique email for different contact', function () {
    Contact::factory()->create([
        'organization_id' => $this->org->id,
        'email' => 'taken@example.com',
    ]);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/contacts/{$contact->id}", [
            'email' => 'taken@example.com',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('update returns 404 for contact in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/contacts/{$otherContact->id}", [
            'name' => 'Should Fail',
        ], $this->headers)
        ->assertNotFound();
});

// --- Destroy ---

test('destroy deletes contact and returns 204', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/contacts/{$contact->id}", [], $this->headers)
        ->assertNoContent();

    expect(Contact::find($contact->id))->toBeNull();
});

test('destroy returns 404 for contact in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/contacts/{$otherContact->id}", [], $this->headers)
        ->assertNotFound();
});
