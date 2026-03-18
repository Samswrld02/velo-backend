<?php

use App\Enums\AppRole;
use App\Models\Inbox;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->admin->id]);
});

test('unauthenticated request returns 401', function (): void {
    $this->getJson('/api/v1/automation-rules', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('missing org header returns 422', function (): void {
    $this->actingAs($this->user)
        ->getJson('/api/v1/automation-rules')
        ->assertStatus(422);
});

test('index returns org-scoped rules only', function (): void {
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);

    // Rule in another org — should not appear
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    InboxAutomationRule::factory()->create(['inbox_id' => $otherInbox->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/automation-rules', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $rule->id);
});

test('index filters by inbox_id', function (): void {
    InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);

    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxAutomationRule::factory()->create(['inbox_id' => $otherInbox->id]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/automation-rules?filter[inbox_id]={$this->inbox->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1);
});

test('index returns 422 for filter inbox_id from other org', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/automation-rules?filter[inbox_id]={$otherInbox->id}", ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'De opgegeven inbox behoort niet tot deze organisatie.');
});

test('show returns rule with actions', function (): void {
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
    InboxAutomationAction::factory()->create(['rule_id' => $rule->id, 'order_index' => 0]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/automation-rules/{$rule->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('id', $rule->id)
        ->assertJsonCount(1, 'actions');
});

test('show returns 404 for cross-org rule', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $otherInbox->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/automation-rules/{$rule->id}", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('store creates rule as admin', function (): void {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/automation-rules', [
            'inbox_id' => $this->inbox->id,
            'name' => 'Auto-reply on create',
            'event_type' => 'ticket_created',
            'is_active' => true,
            'conditions' => [],
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('name', 'Auto-reply on create')
        ->assertJsonPath('event_type', 'ticket_created')
        ->assertJsonPath('is_active', true);

    $this->assertDatabaseCount('inbox_automation_rules', 1);
});

test('store returns 403 for non-admin', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/automation-rules', [
            'inbox_id' => $this->inbox->id,
            'name' => 'Test rule',
            'event_type' => 'ticket_created',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('store returns 422 for inbox from other org', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/automation-rules', [
            'inbox_id' => $otherInbox->id,
            'name' => 'Test rule',
            'event_type' => 'ticket_created',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable();
});

test('store validates event_type', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/automation-rules', [
            'inbox_id' => $this->inbox->id,
            'name' => 'Test rule',
            'event_type' => 'invalid_event',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable();
});

test('update modifies rule fields', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'name' => 'Old name',
        'is_active' => true,
    ]);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/automation-rules/{$rule->id}", [
            'name' => 'New name',
            'is_active' => false,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('name', 'New name')
        ->assertJsonPath('is_active', false);
});

test('update returns 404 for cross-org rule', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $otherInbox->id]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/automation-rules/{$rule->id}", ['name' => 'Hacked'], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy deletes rule and cascades to actions', function (): void {
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
    InboxAutomationAction::factory()->create(['rule_id' => $rule->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/automation-rules/{$rule->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    $this->assertDatabaseCount('inbox_automation_rules', 0);
    $this->assertDatabaseCount('inbox_automation_actions', 0);
});

test('destroy returns 404 for cross-org rule', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $otherInbox->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/automation-rules/{$rule->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});
