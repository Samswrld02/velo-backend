<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
});

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/export/database')
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database')
        ->assertStatus(422);
});

test('non-admin user returns 403', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('admin user receives JSON download', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertDownload();
});

test('response JSON contains expected table keys', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $data = json_decode($response->streamedContent(), true);

    expect($data)
        ->toBeArray()
        ->toHaveKey('organizations')
        ->toHaveKey('users')
        ->toHaveKey('tickets')
        ->toHaveKey('contacts')
        ->toHaveKey('inboxes')
        ->toHaveKey('crm_pipelines')
        ->toHaveKey('crm_deals')
        ->toHaveKey('sla_policies');
});

test('users rows do NOT contain password field', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $data = json_decode($response->streamedContent(), true);
    expect($data)->toBeArray();

    foreach ($data['users'] as $row) {
        expect($row)->not->toHaveKey('password');
        expect($row)->not->toHaveKey('remember_token');
    }
});

test('inboxes rows do NOT contain gmail_credentials field', function () {
    Inbox::factory()->gmail()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $data = json_decode($response->streamedContent(), true);
    expect($data)->toBeArray();

    foreach ($data['inboxes'] as $row) {
        expect($row)->not->toHaveKey('gmail_credentials');
    }
});

test('organizations rows do NOT contain trello_api_token field', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $data = json_decode($response->streamedContent(), true);
    expect($data)->toBeArray();

    foreach ($data['organizations'] as $row) {
        expect($row)->not->toHaveKey('trello_api_token');
    }
});

test('security audit log entry is created', function () {
    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    $response->streamedContent(); // consume stream so callback executes

    $log = SecurityAuditLog::where('action', 'admin.export.database')->first();
    expect($log)->not->toBeNull();
    expect($log->user_id)->toBe($this->admin->id);
    expect($log->resource_type)->toBe('database');
});

test('rows from all orgs appear in export', function () {
    $otherOrg = Organization::factory()->create();
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Contact A']);
    Contact::factory()->create(['organization_id' => $otherOrg->id, 'name' => 'Contact B']);

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/export/database', ['X-Organization-Id' => $this->org->id]);

    $data = json_decode($response->streamedContent(), true);
    expect($data)->toBeArray();
    $contactNames = array_column($data['contacts'], 'name');

    expect($contactNames)->toContain('Contact A');
    expect($contactNames)->toContain('Contact B');
});
