<?php

use App\Enums\AppRole;
use App\Models\AutomationExecutionLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
});

test('unauthenticated request returns 401', function () {
    $this->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('missing X-Organization-Id header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs")
        ->assertStatus(422);
});

test('returns empty array when no logs exist', function () {
    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(0);
});

test('returns logs ordered by executed_at descending', function () {
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
    $action = InboxAutomationAction::factory()->create(['rule_id' => $rule->id]);

    $olderLog = AutomationExecutionLog::create([
        'ticket_id' => $this->ticket->id,
        'rule_id' => $rule->id,
        'action_id' => $action->id,
        'event_type' => 'ticket_created',
        'action_type' => 'send_email',
        'status' => 'success',
        'executed_at' => now()->subHours(2),
    ]);

    $newerLog = AutomationExecutionLog::create([
        'ticket_id' => $this->ticket->id,
        'rule_id' => $rule->id,
        'action_id' => $action->id,
        'event_type' => 'message_added',
        'action_type' => 'send_email',
        'status' => 'success',
        'executed_at' => now()->subHour(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2);

    $data = $response->json();
    expect($data[0]['id'])->toBe($newerLog->id);
    expect($data[1]['id'])->toBe($olderLog->id);
});

test('logs include embedded rule and action', function () {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'name' => 'Welkomstmail nieuw ticket',
        'event_type' => 'ticket_created',
    ]);
    $action = InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
    ]);

    AutomationExecutionLog::create([
        'ticket_id' => $this->ticket->id,
        'rule_id' => $rule->id,
        'action_id' => $action->id,
        'event_type' => 'ticket_created',
        'action_type' => 'send_email',
        'status' => 'success',
        'executed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonStructure([
            [
                'id',
                'ticket_id',
                'rule_id',
                'action_id',
                'event_type',
                'action_type',
                'action_details',
                'status',
                'error_message',
                'executed_at',
                'rule' => ['id', 'name', 'event_type', 'is_active'],
                'action' => ['id', 'rule_id', 'action_type', 'action_config'],
            ],
        ]);

    expect($response->json('0.rule.name'))->toBe('Welkomstmail nieuw ticket');
    expect($response->json('0.action.action_type'))->toBe('send_email');
});

test('log with null action_id returns null action', function () {
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);

    AutomationExecutionLog::create([
        'ticket_id' => $this->ticket->id,
        'rule_id' => $rule->id,
        'action_id' => null,
        'event_type' => 'ticket_created',
        'action_type' => 'send_email',
        'status' => 'failed',
        'error_message' => 'Actie niet gevonden.',
        'executed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect($response->json('0.action_id'))->toBeNull();
    expect($response->json('0.action'))->toBeNull();
});

test('failed log exposes error_message and status', function () {
    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
    $action = InboxAutomationAction::factory()->create(['rule_id' => $rule->id]);

    AutomationExecutionLog::create([
        'ticket_id' => $this->ticket->id,
        'rule_id' => $rule->id,
        'action_id' => $action->id,
        'event_type' => 'ticket_created',
        'action_type' => 'send_email',
        'status' => 'failed',
        'error_message' => 'Postmark verzending mislukt: Unauthorized',
        'action_details' => ['to' => 'agent@example.com'],
        'executed_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect($response->json('0.status'))->toBe('failed');
    expect($response->json('0.error_message'))->toBe('Postmark verzending mislukt: Unauthorized');
    expect($response->json('0.action_details.to'))->toBe('agent@example.com');
});

test('ticket from another org returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}/automation-logs", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('admin can access logs without inbox membership', function () {
    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);
    // Deliberately NOT creating InboxUser for admin

    $rule = InboxAutomationRule::factory()->create(['inbox_id' => $this->inbox->id]);
    $action = InboxAutomationAction::factory()->create(['rule_id' => $rule->id]);

    AutomationExecutionLog::create([
        'ticket_id' => $this->ticket->id,
        'rule_id' => $rule->id,
        'action_id' => $action->id,
        'event_type' => 'ticket_created',
        'action_type' => 'send_email',
        'status' => 'success',
        'executed_at' => now(),
    ]);

    $response = $this->actingAs($admin)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1);
});

test('non-inbox-member returns 403', function () {
    $nonMember = User::factory()->create();
    UserRole::create(['user_id' => $nonMember->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $nonMember->id]);
    // Deliberately NOT creating InboxUser for nonMember

    $this->actingAs($nonMember)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/automation-logs", ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});
