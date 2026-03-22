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
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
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

function createTicket(array $overrides = []): Ticket
{
    return Ticket::factory()->create(array_merge([
        'organization_id' => test()->org->id,
        'inbox_id' => test()->inbox->id,
        'requester_id' => test()->contact->id,
    ], $overrides));
}

// --- Bulk Update ---

test('bulk update status changes multiple tickets', function () {
    Event::fake([TicketUpdated::class]);

    $tickets = collect([
        createTicket(['status' => TicketStatus::New]),
        createTicket(['status' => TicketStatus::InProgress]),
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => $tickets->pluck('id')->toArray(),
            'action' => 'status',
            'status' => 'resolved',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 2)
        ->assertJsonPath('total', 2);

    foreach ($tickets as $ticket) {
        $ticket->refresh();
        expect($ticket->status)->toBe(TicketStatus::Resolved);
        expect($ticket->resolved_at)->not->toBeNull();
    }

    Event::assertDispatchedTimes(TicketUpdated::class, 2);
});

test('bulk update status skips tickets already at target status', function () {
    Event::fake([TicketUpdated::class]);

    $alreadyClosed = createTicket(['status' => TicketStatus::Closed, 'closed_at' => now()]);
    $open = createTicket(['status' => TicketStatus::New]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$alreadyClosed->id, $open->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 1)
        ->assertJsonPath('total', 2);

    Event::assertDispatchedTimes(TicketUpdated::class, 1);
});

test('bulk update status creates Dutch activity log entries', function () {
    $tickets = collect([
        createTicket(['status' => TicketStatus::New]),
        createTicket(['status' => TicketStatus::InProgress]),
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => $tickets->pluck('id')->toArray(),
            'action' => 'status',
            'status' => 'resolved',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $logs = ActivityLog::where('event_type', 'status_changed')->get();
    expect($logs)->toHaveCount(2);
    expect($logs->pluck('details.new_value')->unique()->toArray())->toBe(['Opgelost']);
});

test('bulk update status dispatches automation jobs for closed tickets', function () {
    Queue::fake();

    $ticket = createTicket(['status' => TicketStatus::New]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($ticket) {
        return $job->inboxId === $ticket->inbox_id
            && $job->eventType === 'ticket_closed'
            && $job->ticketId === $ticket->id;
    });
});

test('bulk update priority changes multiple tickets', function () {
    Event::fake([TicketUpdated::class]);

    $tickets = collect([
        createTicket(['priority' => TicketPriority::Low]),
        createTicket(['priority' => TicketPriority::Normal]),
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => $tickets->pluck('id')->toArray(),
            'action' => 'priority',
            'priority' => 'critical',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 2);

    foreach ($tickets as $ticket) {
        $ticket->refresh();
        expect($ticket->priority)->toBe(TicketPriority::Critical);
    }

    $logs = ActivityLog::where('event_type', 'priority_changed')->get();
    expect($logs)->toHaveCount(2);
    expect($logs->first()->details['new_value'])->toBe('Kritiek');
});

test('bulk assign adds assignee to tickets', function () {
    $assignee = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignee->id]);

    $tickets = collect([
        createTicket(),
        createTicket(),
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => $tickets->pluck('id')->toArray(),
            'action' => 'assign',
            'assignee_id' => $assignee->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 2);

    foreach ($tickets as $ticket) {
        expect(TicketAssignee::where('ticket_id', $ticket->id)->where('user_id', $assignee->id)->exists())->toBeTrue();
    }
});

test('bulk assign skips tickets already assigned to the user', function () {
    $assignee = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignee->id]);

    $ticket = createTicket();
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $assignee->id]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'assign',
            'assignee_id' => $assignee->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 0);
});

test('bulk unassign removes all assignees from tickets', function () {
    $assignee = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignee->id]);

    $ticket = createTicket();
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $assignee->id]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'unassign',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 1);

    expect(TicketAssignee::where('ticket_id', $ticket->id)->count())->toBe(0);
});

test('bulk add tags adds tags to tickets', function () {
    $ticket = createTicket(['tags' => ['existing']]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'add_tags',
            'tags' => ['new-tag', 'another-tag'],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('updated', 1);

    $ticket->refresh();
    expect($ticket->tags)->toBe(['existing', 'new-tag', 'another-tag']);

    $logs = ActivityLog::where('event_type', 'tag_added')->get();
    expect($logs)->toHaveCount(2);
});

test('bulk remove tags removes tags from tickets', function () {
    $ticket = createTicket(['tags' => ['billing', 'urgent', 'keep']]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'remove_tags',
            'tags' => ['billing', 'urgent'],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('updated', 1);

    $ticket->refresh();
    expect($ticket->tags)->toBe(['keep']);

    $logs = ActivityLog::where('event_type', 'tag_removed')->get();
    expect($logs)->toHaveCount(2);
});

test('bulk update rejects more than 50 tickets', function () {
    $ids = array_map(fn () => fake()->uuid(), range(1, 51));

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => $ids,
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ticket_ids']);
});

test('bulk update rejects invalid action', function () {
    $ticket = createTicket();

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'invalid_action',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['action']);
});

test('bulk update rejects cross-org tickets', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$otherTicket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ticket_ids.0']);
});

test('unauthenticated bulk update returns 401', function () {
    $this->postJson('/api/v1/tickets/bulk', [
        'ticket_ids' => [fake()->uuid()],
        'action' => 'status',
        'status' => 'closed',
    ], ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

// --- Merge ---

test('merge moves messages from source to target ticket', function () {
    Event::fake([TicketUpdated::class]);

    $target = createTicket();
    $source = createTicket();

    TicketMessage::create([
        'ticket_id' => $source->id,
        'author_type' => 'agent',
        'author_id' => $this->user->id,
        'visibility' => 'public',
        'body' => 'Source message',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$source->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('target_ticket_id', $target->id)
        ->assertJsonPath('merged_count', 1);

    // Source message moved to target
    expect(TicketMessage::where('ticket_id', $target->id)->where('body', 'Source message')->exists())->toBeTrue();

    // System message added about the merge
    expect(TicketMessage::where('ticket_id', $target->id)->where('author_type', 'system')->exists())->toBeTrue();

    // Source ticket closed
    $source->refresh();
    expect($source->status)->toBe(TicketStatus::Closed);
    expect($source->closed_at)->not->toBeNull();
});

test('merge combines tags from source and target', function () {
    Event::fake([TicketUpdated::class]);

    $target = createTicket(['tags' => ['billing', 'urgent']]);
    $source = createTicket(['tags' => ['urgent', 'vip']]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$source->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $target->refresh();
    expect($target->tags)->toBe(['billing', 'urgent', 'vip']);
});

test('merge moves assignees from source to target without duplicates', function () {
    Event::fake([TicketUpdated::class]);

    $assignee1 = User::factory()->create();
    $assignee2 = User::factory()->create();

    $target = createTicket();
    $source = createTicket();

    // Both have assignee1, source also has assignee2
    TicketAssignee::create(['ticket_id' => $target->id, 'user_id' => $assignee1->id]);
    TicketAssignee::create(['ticket_id' => $source->id, 'user_id' => $assignee1->id]);
    TicketAssignee::create(['ticket_id' => $source->id, 'user_id' => $assignee2->id]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$source->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $targetAssignees = TicketAssignee::where('ticket_id', $target->id)->pluck('user_id')->toArray();
    expect($targetAssignees)->toContain($assignee1->id);
    expect($targetAssignees)->toContain($assignee2->id);
    expect($targetAssignees)->toHaveCount(2);
});

test('merge creates activity log entries', function () {
    Event::fake([TicketUpdated::class]);

    $target = createTicket();
    $source = createTicket();

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$source->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect(ActivityLog::where('event_type', 'ticket_merged')->where('ticket_id', $source->id)->exists())->toBeTrue();
    expect(ActivityLog::where('event_type', 'tickets_merged_into')->where('ticket_id', $target->id)->exists())->toBeTrue();
});

test('merge rejects when source contains target', function () {
    $ticket = createTicket();

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$ticket->id],
            'target_ticket_id' => $ticket->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['target_ticket_id']);
});

test('merge rejects more than 10 source tickets', function () {
    $ids = array_map(fn () => fake()->uuid(), range(1, 11));

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => $ids,
            'target_ticket_id' => fake()->uuid(),
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['source_ticket_ids']);
});

test('merge rejects cross-org tickets', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $target = createTicket();

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$otherTicket->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['source_ticket_ids.0']);
});

test('merge multiple sources into target', function () {
    Event::fake([TicketUpdated::class]);

    $target = createTicket();
    $source1 = createTicket();
    $source2 = createTicket();

    TicketMessage::create([
        'ticket_id' => $source1->id,
        'author_type' => 'agent',
        'author_id' => $this->user->id,
        'visibility' => 'public',
        'body' => 'Message from source 1',
    ]);
    TicketMessage::create([
        'ticket_id' => $source2->id,
        'author_type' => 'agent',
        'author_id' => $this->user->id,
        'visibility' => 'public',
        'body' => 'Message from source 2',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$source1->id, $source2->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('merged_count', 2);

    // Both source messages moved to target (plus 1 combined system message)
    $targetMessages = TicketMessage::where('ticket_id', $target->id)->get();
    expect($targetMessages->where('body', 'Message from source 1'))->toHaveCount(1);
    expect($targetMessages->where('body', 'Message from source 2'))->toHaveCount(1);
    expect($targetMessages->where('author_type', 'system'))->toHaveCount(1);

    // Both sources closed
    $source1->refresh();
    $source2->refresh();
    expect($source1->status)->toBe(TicketStatus::Closed);
    expect($source2->status)->toBe(TicketStatus::Closed);
});

test('merge moves notepad entries from source to target', function () {
    Event::fake([TicketUpdated::class]);

    $target = createTicket();
    $source = createTicket();

    DB::table('ticket_notepad_entries')->insert([
        'id' => fake()->uuid(),
        'ticket_id' => $source->id,
        'entry_type' => 'text',
        'content' => 'Notepad content from source',
        'order_index' => 0,
        'created_by' => test()->user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/merge', [
            'source_ticket_ids' => [$source->id],
            'target_ticket_id' => $target->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect(DB::table('ticket_notepad_entries')->where('ticket_id', $target->id)->count())->toBe(1);
    expect(DB::table('ticket_notepad_entries')->where('ticket_id', $source->id)->count())->toBe(0);
});

test('bulk update status dispatches automation jobs for on_hold tickets', function () {
    Queue::fake();

    $ticket = createTicket(['status' => TicketStatus::New]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'on_hold',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($ticket) {
        return $job->inboxId === $ticket->inbox_id
            && $job->eventType === 'ticket_on_hold'
            && $job->ticketId === $ticket->id;
    });
});

test('bulk update priority dispatches automation jobs', function () {
    Queue::fake();

    $ticket = createTicket(['priority' => TicketPriority::Low]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'priority',
            'priority' => 'critical',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($ticket) {
        return $job->inboxId === $ticket->inbox_id
            && $job->eventType === 'priority_changed'
            && $job->ticketId === $ticket->id;
    });
});

test('bulk update returns failed array for unauthorized tickets', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createTicket(['status' => TicketStatus::New]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonStructure(['updated', 'total', 'failed']);
});
