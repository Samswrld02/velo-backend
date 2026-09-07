<?php

use App\Enums\TicketStatus;
use App\Jobs\ProcessScheduledAutomationRulesJob;
use App\Models\AutomationExecutionLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Services\AutomationActionExecutorService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    Http::fake(['*' => Http::response(['MessageID' => 'test-msg-id'])]);
    Event::fake();

    $this->organization = Organization::factory()->create(['name' => 'Test Org']);
    $this->inbox = Inbox::factory()->create([
        'organization_id' => $this->organization->id,
        'email_address' => 'support@test.com',
        'name' => 'Support Inbox',
    ]);
    $this->contact = Contact::factory()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Jan de Vries',
        'email' => 'jan@example.com',
    ]);
    $this->assignee = User::factory()->create(['name' => 'Agent Piet']);
});

function createTicketForSchedule(object $context, array $overrides = []): object
{
    $ticket = Ticket::factory()->create(array_merge([
        'organization_id' => $context->organization->id,
        'inbox_id' => $context->inbox->id,
        'requester_id' => $context->contact->id,
        'subject' => 'Test onderwerp',
        'status' => TicketStatus::New->value,
        'priority' => 'normal',
    ], $overrides));

    TicketAssignee::create([
        'ticket_id' => $ticket->id,
        'user_id' => $context->assignee->id,
    ]);

    return $ticket;
}

function runScheduledJob(): void
{
    (new ProcessScheduledAutomationRulesJob)->handle(
        app(AutomationActionExecutorService::class),
    );
}

test('inactive ticket matching inactivity threshold fires rule', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 24)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com', 'subject' => 'Inactivity reminder'],
    ]);

    $ticket = createTicketForSchedule($this);
    // Make the ticket inactive for 25 hours
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHours(25),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 1);

    $log = AutomationExecutionLog::first();
    expect($log->ticket_id)->toBe($ticket->id);
    expect($log->rule_id)->toBe($rule->id);
    expect($log->event_type)->toBe('inactivity');
    expect($log->status)->toBe('success');
    expect($log->executed_at)->not->toBeNull();
});

test('ticket updated recently is skipped for inactivity rule', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 24)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    // Ticket updated 1 hour ago — within the 24h threshold
    $ticket = createTicketForSchedule($this);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHour(),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 0);
});

test('ticket matching open_age threshold fires rule', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('open_age', 48)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'change_priority',
        'action_config' => ['priority' => 'high'],
    ]);

    $ticket = createTicketForSchedule($this);
    // Make the ticket created 50 hours ago
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'created_at' => now()->subHours(50),
        'updated_at' => now()->subHours(50),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 1);

    $log = AutomationExecutionLog::first();
    expect($log->event_type)->toBe('open_age');
    expect($log->action_type)->toBe('change_priority');
    expect($log->status)->toBe('success');
    expect($log->action_details['priority'])->toBe('high');

    // Verify ticket priority was updated
    $ticket->refresh();
    expect($ticket->priority->value)->toBe('high');
});

test('resolved and closed tickets are skipped', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 1)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    $resolvedTicket = createTicketForSchedule($this, [
        'status' => TicketStatus::Resolved->value,
    ]);
    Ticket::withoutGlobalScopes()->where('id', $resolvedTicket->id)->update([
        'updated_at' => now()->subHours(48),
    ]);

    $closedTicket = createTicketForSchedule($this, [
        'status' => TicketStatus::Closed->value,
    ]);
    Ticket::withoutGlobalScopes()->where('id', $closedTicket->id)->update([
        'updated_at' => now()->subHours(48),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 0);
});

test('idempotency: rule does not fire twice for same ticket', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 24)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    $ticket = createTicketForSchedule($this);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHours(25),
    ]);

    runScheduledJob();
    runScheduledJob();

    // Should still only have 1 log entry — second run is idempotent
    $this->assertDatabaseCount('automation_execution_log', 1);
});

test('change_status action closes the ticket and sets closed_at', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 72)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'change_status',
        'action_config' => ['status' => 'closed'],
    ]);

    $ticket = createTicketForSchedule($this);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHours(73),
    ]);

    runScheduledJob();

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Closed);
    expect($ticket->closed_at)->not->toBeNull();

    $log = AutomationExecutionLog::first();
    expect($log->action_type)->toBe('change_status');
    expect($log->action_details['status'])->toBe('closed');
});

test('change_priority action updates ticket priority', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('open_age', 24)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'change_priority',
        'action_config' => ['priority' => 'critical'],
    ]);

    $ticket = createTicketForSchedule($this, ['priority' => 'normal']);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'created_at' => now()->subHours(25),
        'updated_at' => now()->subHours(25),
    ]);

    runScheduledJob();

    $ticket->refresh();
    expect($ticket->priority->value)->toBe('critical');

    $log = AutomationExecutionLog::first();
    expect($log->action_details['priority'])->toBe('critical');
    expect($log->action_details['previous_priority'])->toBe('normal');
});

test('cross-inbox isolation: rule only matches tickets in its own inbox', function (): void {
    $otherInbox = Inbox::factory()->create([
        'organization_id' => $this->organization->id,
    ]);

    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 24)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    // Ticket in another inbox — should not match
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::New->value,
    ]);
    Ticket::withoutGlobalScopes()->where('id', $otherTicket->id)->update([
        'updated_at' => now()->subHours(48),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 0);
});

test('inactive rules are not processed', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 1)->inactive()->create([
        'inbox_id' => $this->inbox->id,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    $ticket = createTicketForSchedule($this);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHours(48),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 0);
});

test('failed() method logs critical error', function (): void {
    Log::shouldReceive('critical')
        ->once()
        ->with('ProcessScheduledAutomationRulesJob permanently failed', Mockery::hasKey('error'));

    $job = new ProcessScheduledAutomationRulesJob;
    $job->failed(new RuntimeException('Test failure'));
});

test('action failure does not prevent subsequent actions', function (): void {
    $rule = InboxAutomationRule::factory()->scheduled('inactivity', 24)->create([
        'inbox_id' => $this->inbox->id,
    ]);

    // First action: invalid status will fail
    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'change_status',
        'action_config' => ['status' => 'invalid_status'],
        'order_index' => 0,
    ]);

    // Second action should still execute
    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
        'order_index' => 1,
    ]);

    $ticket = createTicketForSchedule($this);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHours(25),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 2);

    $logs = AutomationExecutionLog::orderBy('id')->get();
    expect($logs[0]->status)->toBe('failed');
    expect($logs[0]->error_message)->toContain('Ongeldige status');
    expect($logs[1]->status)->toBe('success');
    expect($logs[1]->action_type)->toBe('send_email');
});

test('no-ops when no scheduled rules exist', function (): void {
    // Create only event-driven rules (no schedule_type)
    InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    $ticket = createTicketForSchedule($this);
    Ticket::withoutGlobalScopes()->where('id', $ticket->id)->update([
        'updated_at' => now()->subHours(48),
    ]);

    runScheduledJob();

    $this->assertDatabaseCount('automation_execution_log', 0);
});
