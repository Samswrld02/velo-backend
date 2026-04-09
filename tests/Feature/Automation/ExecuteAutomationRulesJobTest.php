<?php

use App\Jobs\ExecuteAutomationRulesJob;
use App\Models\AutomationExecutionLog;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\Inbox;
use App\Models\InboxAutomationAction;
use App\Models\InboxAutomationRule;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Services\AutomationActionExecutorService;
use App\Services\PostmarkService;
use App\Services\TemplateVariableService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::fake(['*' => Http::response(['MessageID' => 'test-msg-id'])]);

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
    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Test onderwerp',
    ]);
    TicketAssignee::create([
        'ticket_id' => $this->ticket->id,
        'user_id' => $this->assignee->id,
    ]);
});

function runAutomationJob(string $inboxId, string $eventType, string $ticketId): void
{
    (new ExecuteAutomationRulesJob($inboxId, $eventType, $ticketId))->handle(
        app(AutomationActionExecutorService::class),
    );
}

test('no-ops when no active rules match', function (): void {
    InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'message_added',
        'is_active' => true,
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    $this->assertDatabaseCount('automation_execution_log', 0);
    Http::assertNothingSent();
});

test('no-ops when ticket not found', function (): void {
    InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', 'non-existent-id');

    $this->assertDatabaseCount('automation_execution_log', 0);
});

test('sends email via PostmarkService for send_email action', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => [
            'to_email' => 'notify@example.com',
            'subject' => 'New ticket received',
        ],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && $data['To'] === 'notify@example.com'
            && $data['Subject'] === 'New ticket received'
            && $data['From'] === 'support@test.com';
    });
});

test('substitutes template variables in subject and body', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => [
            'to_email' => 'notify@example.com',
            'subject' => 'Ticket #{ticket_number} - {subject}',
            'body' => '<p>Van: {requester_name} ({requester_email})</p><p>Behandeld door: {assignee_name}</p>',
        ],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($data['Subject'], "#{$this->ticket->ticket_number}")
            && str_contains($data['Subject'], 'Test onderwerp')
            && str_contains($data['HtmlBody'], 'Jan de Vries')
            && str_contains($data['HtmlBody'], 'jan@example.com')
            && str_contains($data['HtmlBody'], 'Agent Piet');
    });
});

test('uses template from database when template_id set', function (): void {
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->organization->id,
        'subject' => 'Template: {ticket_number}',
        'body_html' => '<h1>Hi {requester_name}</h1>',
    ]);

    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
        'template_id' => $template->id,
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($data['Subject'], "Template: {$this->ticket->ticket_number}")
            && str_contains($data['HtmlBody'], 'Hi Jan de Vries');
    });
});

test('falls back to action_config subject when no template', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => [
            'to_email' => 'notify@example.com',
            'subject' => 'Custom fallback subject',
        ],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    Http::assertSent(function ($request) {
        return $request->data()['Subject'] === 'Custom fallback subject';
    });
});

test('logs success to automation_execution_log', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    $action = InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    $this->assertDatabaseCount('automation_execution_log', 1);

    $log = AutomationExecutionLog::first();
    expect($log->ticket_id)->toBe($this->ticket->id);
    expect($log->rule_id)->toBe($rule->id);
    expect($log->action_id)->toBe($action->id);
    expect($log->event_type)->toBe('ticket_created');
    expect($log->action_type)->toBe('send_email');
    expect($log->status)->toBe('success');
    expect($log->error_message)->toBeNull();
    expect($log->executed_at)->not->toBeNull();
    expect($log->action_details['to'])->toBe('notify@example.com');
    expect($log->action_details['message_id'])->toBe('test-msg-id');
});

test('logs failure and continues on error', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    // First action will fail
    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'fail@example.com'],
        'order_index' => 0,
    ]);

    // Second action should still execute
    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'success@example.com'],
        'order_index' => 1,
    ]);

    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->with('support@test.com', 'fail@example.com', Mockery::any(), Mockery::any())
        ->andThrow(new RuntimeException('Postmark verzending mislukt: Unauthorized'));
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->with('support@test.com', 'success@example.com', Mockery::any(), Mockery::any())
        ->andReturn(['MessageID' => 'success-id']);

    $executor = new AutomationActionExecutorService(
        $postmarkService,
        app(TemplateVariableService::class),
    );

    (new ExecuteAutomationRulesJob($this->inbox->id, 'ticket_created', $this->ticket->id))->handle(
        $executor,
    );

    $this->assertDatabaseCount('automation_execution_log', 2);

    $logs = AutomationExecutionLog::orderBy('id')->get();
    expect($logs[0]->status)->toBe('failed');
    expect($logs[0]->error_message)->toContain('Postmark verzending mislukt');
    expect($logs[0]->executed_at)->not->toBeNull();
    expect($logs[1]->status)->toBe('success');
    expect($logs[1]->executed_at)->not->toBeNull();
});

test('executes multiple actions in order_index order', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_config' => ['to_email' => 'second@example.com'],
        'order_index' => 1,
    ]);
    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_config' => ['to_email' => 'first@example.com'],
        'order_index' => 0,
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    $logs = AutomationExecutionLog::orderBy('id')->get();
    expect($logs)->toHaveCount(2);
    expect($logs[0]->action_details['to'])->toBe('first@example.com');
    expect($logs[1]->action_details['to'])->toBe('second@example.com');
});

test('does not execute inactive rules', function (): void {
    $rule = InboxAutomationRule::factory()->inactive()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_config' => ['to_email' => 'test@example.com'],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    $this->assertDatabaseCount('automation_execution_log', 0);
    Http::assertNothingSent();
});

test('only executes rules matching event_type', function (): void {
    $matchingRule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_closed',
        'is_active' => true,
    ]);
    InboxAutomationAction::factory()->create([
        'rule_id' => $matchingRule->id,
        'action_config' => ['to_email' => 'closed@example.com'],
    ]);

    $nonMatchingRule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);
    InboxAutomationAction::factory()->create([
        'rule_id' => $nonMatchingRule->id,
        'action_config' => ['to_email' => 'created@example.com'],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_closed', $this->ticket->id);

    $this->assertDatabaseCount('automation_execution_log', 1);

    $log = AutomationExecutionLog::first();
    expect($log->action_details['to'])->toBe('closed@example.com');
});

test('assignee defaults to Niet toegewezen when no assignee', function (): void {
    // Remove the assignee
    TicketAssignee::where('ticket_id', $this->ticket->id)->delete();

    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_config' => [
            'to_email' => 'notify@example.com',
            'body' => '<p>Assignee: {assignee_name}</p>',
        ],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    Http::assertSent(function ($request) {
        return str_contains($request->data()['HtmlBody'], 'Niet toegewezen');
    });
});

test('falls back to action_config when template is deleted', function (): void {
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->organization->id,
        'subject' => 'Template subject',
        'body_html' => '<p>Template body</p>',
    ]);

    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    $action = InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => [
            'to_email' => 'notify@example.com',
            'subject' => 'Fallback subject',
            'body' => '<p>Fallback body</p>',
        ],
        'template_id' => $template->id,
    ]);

    // Delete the template to simulate it being removed
    $template->forceDelete();

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $data['Subject'] === 'Fallback subject'
            && str_contains($data['HtmlBody'], 'Fallback body');
    });
});

test('logs failure when no recipient email available', function (): void {
    // Clear the requester email so there's no fallback
    DB::table('contacts')->where('id', $this->contact->id)->update(['email' => '']);

    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    $action = InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => [], // No to_email configured
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    $this->assertDatabaseCount('automation_execution_log', 1);

    $log = AutomationExecutionLog::first();
    expect($log->status)->toBe('failed');
    expect($log->error_message)->toContain('Geen ontvanger');
    expect($log->action_id)->toBe($action->id);
});

test('double dispatch creates separate log entries', function (): void {
    $rule = InboxAutomationRule::factory()->create([
        'inbox_id' => $this->inbox->id,
        'event_type' => 'ticket_created',
        'is_active' => true,
    ]);

    InboxAutomationAction::factory()->create([
        'rule_id' => $rule->id,
        'action_type' => 'send_email',
        'action_config' => ['to_email' => 'notify@example.com'],
    ]);

    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);
    runAutomationJob($this->inbox->id, 'ticket_created', $this->ticket->id);

    $this->assertDatabaseCount('automation_execution_log', 2);

    $logs = AutomationExecutionLog::orderBy('id')->get();
    expect($logs[0]->status)->toBe('success');
    expect($logs[1]->status)->toBe('success');
});
