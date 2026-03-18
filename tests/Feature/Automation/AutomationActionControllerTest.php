<?php

use App\Enums\AppRole;
use App\Models\EmailTemplate;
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

    $this->rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
});

test('index returns actions ordered by order_index', function (): void {
    InboxAutomationAction::factory()->create(['rule_id' => $this->rule->id, 'order_index' => 2]);
    InboxAutomationAction::factory()->create(['rule_id' => $this->rule->id, 'order_index' => 0]);
    InboxAutomationAction::factory()->create(['rule_id' => $this->rule->id, 'order_index' => 1]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/automation-rules/{$this->rule->id}/actions", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(3);

    $data = $response->json();
    expect($data[0]['order_index'])->toBe(0);
    expect($data[1]['order_index'])->toBe(1);
    expect($data[2]['order_index'])->toBe(2);
});

test('index returns 404 for cross-org rule', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherRule = InboxAutomationRule::factory()->create(['inbox_id' => $otherInbox->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/automation-rules/{$otherRule->id}/actions", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('store creates action under rule', function (): void {
    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/automation-rules/{$this->rule->id}/actions", [
            'action_type' => 'send_email',
            'action_config' => [
                'to_email' => 'test@example.com',
                'subject' => 'Auto response',
            ],
            'order_index' => 0,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('action_type', 'send_email')
        ->assertJsonPath('rule_id', $this->rule->id);

    $this->assertDatabaseCount('inbox_automation_actions', 1);
});

test('store auto-assigns order_index when not provided', function (): void {
    InboxAutomationAction::factory()->create(['rule_id' => $this->rule->id, 'order_index' => 2]);

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/automation-rules/{$this->rule->id}/actions", [
            'action_type' => 'send_email',
            'action_config' => [
                'to_email' => 'test@example.com',
            ],
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('order_index', 3);
});

test('store returns 422 for invalid to_email', function (): void {
    $this->actingAs($this->admin)
        ->postJson("/api/v1/automation-rules/{$this->rule->id}/actions", [
            'action_type' => 'send_email',
            'action_config' => [
                'to_email' => 'not-an-email',
            ],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable();
});

test('store with template_id links template', function (): void {
    $template = EmailTemplate::factory()->create(['organization_id' => $this->org->id]);

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/automation-rules/{$this->rule->id}/actions", [
            'action_type' => 'send_email',
            'action_config' => ['to_email' => 'test@example.com'],
            'template_id' => $template->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('template_id', $template->id);
});

test('update modifies action', function (): void {
    $action = InboxAutomationAction::factory()->create([
        'rule_id' => $this->rule->id,
        'action_config' => ['to_email' => 'old@example.com'],
    ]);

    $response = $this->actingAs($this->admin)
        ->patchJson("/api/v1/automation-rules/{$this->rule->id}/actions/{$action->id}", [
            'action_config' => ['to_email' => 'new@example.com'],
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('action_config.to_email', 'new@example.com');
});

test('update returns 404 if action belongs to different rule', function (): void {
    $otherRule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
    $action = InboxAutomationAction::factory()->create(['rule_id' => $otherRule->id]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/automation-rules/{$this->rule->id}/actions/{$action->id}", [
            'order_index' => 5,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy deletes action', function (): void {
    $action = InboxAutomationAction::factory()->create(['rule_id' => $this->rule->id]);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/automation-rules/{$this->rule->id}/actions/{$action->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    $this->assertDatabaseCount('inbox_automation_actions', 0);
});

test('non-admin gets 403 on store', function (): void {
    $this->actingAs($this->user)
        ->postJson("/api/v1/automation-rules/{$this->rule->id}/actions", [
            'action_type' => 'send_email',
            'action_config' => ['to_email' => 'test@example.com'],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});
