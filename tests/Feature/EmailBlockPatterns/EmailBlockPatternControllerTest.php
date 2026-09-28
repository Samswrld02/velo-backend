<?php

use App\Enums\AppRole;
use App\Models\EmailBlockPattern;
use App\Models\Inbox;
use App\Models\InboxUser;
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

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);
});

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/email-block-patterns', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('missing org header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/email-block-patterns')
        ->assertStatus(422);
});

test('index returns only current-org patterns', function () {
    EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);
    EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'spam@',
        'match_type' => 'exact',
        'created_by' => $this->user->id,
    ]);

    // Pattern from another org — should not appear
    $otherOrg = Organization::factory()->create();
    EmailBlockPattern::create([
        'organization_id' => $otherOrg->id,
        'pattern' => 'other@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/email-block-patterns', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2);
});

test('show returns pattern', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/email-block-patterns/{$pattern->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('id', $pattern->id)
        ->assertJsonPath('pattern', 'noreply@')
        ->assertJsonPath('match_type', 'contains');
});

test('show cross-org pattern returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $pattern = EmailBlockPattern::create([
        'organization_id' => $otherOrg->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/email-block-patterns/{$pattern->id}", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('store creates pattern and returns 201', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => 'noreply@example.com',
            'match_type' => 'exact',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonStructure(['id', 'organization_id', 'pattern', 'match_type', 'is_active', 'created_by', 'created_at'])
        ->assertJsonPath('pattern', 'noreply@example.com')
        ->assertJsonPath('match_type', 'exact')
        ->assertJsonPath('organization_id', $this->org->id)
        ->assertJsonPath('created_by', $this->admin->id);
});

test('store sets organization_id and created_by automatically', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => 'test@',
            'match_type' => 'starts_with',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $pattern = EmailBlockPattern::first();
    expect($pattern->organization_id)->toBe($this->org->id);
    expect($pattern->created_by)->toBe($this->admin->id);
});

test('store with invalid match_type returns 422', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => 'test',
            'match_type' => 'invalid',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['match_type']);
});

test('store with invalid regex returns 422', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => '[invalid regex',
            'match_type' => 'regex',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['pattern']);
});

test('store with valid regex succeeds', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => '^noreply@.*\.com$',
            'match_type' => 'regex',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();
});

test('update toggles is_active', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/email-block-patterns/{$pattern->id}", [
            'is_active' => false,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('is_active', false);
});

test('update cross-org pattern returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $pattern = EmailBlockPattern::create([
        'organization_id' => $otherOrg->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/email-block-patterns/{$pattern->id}", [
            'is_active' => false,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy deletes pattern and returns 204', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'delete-me@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/email-block-patterns/{$pattern->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(EmailBlockPattern::find($pattern->id))->toBeNull();
});

test('store with nested quantifier redos pattern returns 422', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => '(a+)+',
            'match_type' => 'regex',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['pattern']);
});

test('store with alternation redos pattern returns 422', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/email-block-patterns', [
            'pattern' => '(a|aa)+',
            'match_type' => 'regex',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['pattern']);
});

test('update with redos pattern returns 422', function () {
    $pattern = EmailBlockPattern::create([
        'organization_id' => $this->org->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/email-block-patterns/{$pattern->id}", [
            'pattern' => '(a+)+',
            'match_type' => 'regex',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['pattern']);
});

test('destroy cross-org pattern returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $pattern = EmailBlockPattern::create([
        'organization_id' => $otherOrg->id,
        'pattern' => 'noreply@',
        'match_type' => 'contains',
        'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/email-block-patterns/{$pattern->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});
