<?php

use App\Enums\AppRole;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketUpdated;
use App\Jobs\ExecuteAutomationRulesJob;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/tickets', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/tickets')
        ->assertStatus(422);
});

test('non-member organization returns 403', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/tickets', ['X-Organization-Id' => $otherOrg->id])
        ->assertForbidden();
});

test('store creates ticket and returns 201 with correct JSON shape', function () {
    Event::fake([TicketUpdated::class]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Test ticket subject',
            'description' => 'Test description',
            'priority' => 'high',
            'tags' => ['billing', 'urgent'],
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonStructure([
            'id', 'ticket_number', 'subject', 'description', 'status',
            'priority', 'type', 'channel', 'tags', 'organization_id',
            'inbox_id', 'requester_id', 'created_by', 'created_at', 'updated_at',
            'requester' => ['id', 'name', 'email'],
            'inbox' => ['id', 'name', 'email_address'],
        ])
        ->assertJsonPath('subject', 'Test ticket subject')
        ->assertJsonPath('status', 'new')
        ->assertJsonPath('priority', 'high')
        ->assertJsonPath('type', 'incident')
        ->assertJsonPath('channel', 'portal')
        ->assertJsonPath('tags', ['billing', 'urgent'])
        ->assertJsonPath('organization_id', $this->org->id)
        ->assertJsonPath('created_by', $this->user->id)
        ->assertJsonPath('ticket_number', 1);

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'created');
});

test('store inherits priority from contact when not provided', function () {
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => 'high',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $contact->id,
            'subject' => 'Priority inheritance test',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('priority', 'high');
});

test('store with explicit priority overrides contact default', function () {
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'priority' => 'high',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $contact->id,
            'subject' => 'Priority override test',
            'priority' => 'low',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('priority', 'low');
});

test('store creates activity log entry', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Activity log test',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $log = ActivityLog::where('event_type', 'ticket_created')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_name)->toBe($this->user->name);
    expect($log->ticket_subject)->toBe('Activity log test');
});

test('show returns ticket with loaded relations', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$ticket->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonStructure([
            'id', 'ticket_number', 'subject', 'status', 'priority',
            'requester' => ['id', 'name', 'email'],
            'inbox' => ['id', 'name'],
            'assignees',
            'messages_count',
        ])
        ->assertJsonPath('id', $ticket->id);
});

test('show returns 404 for ticket in another organization', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('update changes status and sets resolved_at timestamp', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::New,
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'resolved',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('status', 'resolved');

    $ticket->refresh();
    expect($ticket->resolved_at)->not->toBeNull();
    expect($ticket->closed_at)->toBeNull();

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'updated');
});

test('update to closed sets closed_at timestamp', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::Resolved,
        'resolved_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('status', 'closed');

    $ticket->refresh();
    expect($ticket->closed_at)->not->toBeNull();
});

test('reopening a ticket clears resolved_at and closed_at', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::Resolved,
        'resolved_at' => now(),
        'closed_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'new',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('status', 'new');

    $ticket->refresh();
    expect($ticket->resolved_at)->toBeNull();
    expect($ticket->closed_at)->toBeNull();
});

test('update status change creates Dutch activity log entry', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::New,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'in_progress',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = ActivityLog::where('event_type', 'status_changed')->first();
    expect($log)->not->toBeNull();
    expect($log->details['old_value'])->toBe('Nieuw');
    expect($log->details['new_value'])->toBe('In behandeling');
});

test('update priority change creates Dutch activity log entry', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'priority' => TicketPriority::Normal,
    ]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $this->user->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'priority' => 'critical',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = ActivityLog::where('event_type', 'priority_changed')->first();
    expect($log)->not->toBeNull();
    expect($log->details['old_value'])->toBe('Normaal');
    expect($log->details['new_value'])->toBe('Kritiek');
});

test('destroy deletes ticket and returns 204', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$ticket->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(Ticket::find($ticket->id))->toBeNull();

    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'deleted');
});

test('update to on_hold sets status and clears timestamps', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::Resolved,
        'resolved_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'on_hold',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('status', 'on_hold');

    $ticket->refresh();
    expect($ticket->resolved_at)->toBeNull();
    expect($ticket->closed_at)->toBeNull();
});

test('update to on_hold dispatches ticket_on_hold automation job', function () {
    Queue::fake();

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::InProgress,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'on_hold',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($ticket) {
        return $job->inboxId === $ticket->inbox_id
            && $job->eventType === 'ticket_on_hold'
            && $job->ticketId === $ticket->id;
    });
});

test('update to on_hold creates Dutch activity log entry', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::InProgress,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'on_hold',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = ActivityLog::where('event_type', 'status_changed')->first();
    expect($log)->not->toBeNull();
    expect($log->details['old_value'])->toBe('In behandeling');
    expect($log->details['new_value'])->toBe('In wacht');
});

test('update to waiting_for_customer sets status and clears timestamps', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::Resolved,
        'resolved_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'waiting_for_customer',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('status', 'waiting_for_customer');

    $ticket->refresh();
    expect($ticket->resolved_at)->toBeNull();
    expect($ticket->closed_at)->toBeNull();
});

test('update to waiting_for_customer dispatches ticket_waiting_for_customer automation job', function () {
    Queue::fake();

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::InProgress,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'waiting_for_customer',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($ticket) {
        return $job->inboxId === $ticket->inbox_id
            && $job->eventType === 'ticket_waiting_for_customer'
            && $job->ticketId === $ticket->id;
    });
});

test('update to waiting_for_customer creates Dutch activity log entry', function () {
    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::InProgress,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", [
            'status' => 'waiting_for_customer',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $log = ActivityLog::where('event_type', 'status_changed')->first();
    expect($log)->not->toBeNull();
    expect($log->details['old_value'])->toBe('In behandeling');
    expect($log->details['new_value'])->toBe('Wacht op klant');
});

test('store returns 422 for missing required fields', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inbox_id', 'requester_id', 'subject']);
});

test('store dispatches ExecuteAutomationRulesJob for ticket_created', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Automation dispatch test',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function (ExecuteAutomationRulesJob $job) {
        return $job->inboxId === $this->inbox->id
            && $job->eventType === 'ticket_created';
    });
});

test('update on a ticket without inbox succeeds and skips automation jobs', function (array $payload) {
    Queue::fake();

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => null,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::InProgress,
        'priority' => TicketPriority::Normal,
    ]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $this->user->id]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", $payload, ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Queue::assertNotPushed(ExecuteAutomationRulesJob::class);
})->with([
    'closed' => [['status' => 'closed']],
    'on hold' => [['status' => 'on_hold']],
    'waiting for customer' => [['status' => 'waiting_for_customer']],
    'priority changed' => [['priority' => 'high']],
]);
