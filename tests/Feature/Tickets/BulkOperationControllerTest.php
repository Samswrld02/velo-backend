<?php

use App\Enums\AppRole;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketUpdated;
use App\Models\ActivityLog;
use App\Models\BulkOperation;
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

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

function createBulkTicket(array $overrides = []): Ticket
{
    return Ticket::factory()->create(array_merge([
        'organization_id' => test()->org->id,
        'inbox_id' => test()->inbox->id,
        'requester_id' => test()->contact->id,
    ], $overrides));
}

// --- Bulk update returns bulk_operation_id ---

test('bulk update returns bulk_operation_id on success', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['status' => TicketStatus::New]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonStructure(['bulk_operation_id'])
        ->assertJsonPath('updated', 1);

    $bulkOpId = $response->json('bulk_operation_id');
    expect($bulkOpId)->not->toBeNull();

    $bulkOp = BulkOperation::find($bulkOpId);
    expect($bulkOp->operation_type)->toBe('bulk_update');
    expect($bulkOp->action)->toBe('status');
    expect($bulkOp->is_undoable)->toBeTrue();
    expect($bulkOp->ticket_ids)->toBe([$ticket->id]);
    expect($bulkOp->snapshot[$ticket->id]['status'])->toBe('new');
});

test('bulk update returns null bulk_operation_id when nothing changed', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['status' => TicketStatus::Closed, 'closed_at' => now()]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('bulk_operation_id', null);
});

// --- Undo status change ---

test('undo reverts bulk status change', function () {
    Event::fake([TicketUpdated::class]);

    $ticket1 = createBulkTicket(['status' => TicketStatus::New]);
    $ticket2 = createBulkTicket(['status' => TicketStatus::InProgress]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket1->id, $ticket2->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('message', 'Bulkbewerking ongedaan gemaakt.');

    $ticket1->refresh();
    $ticket2->refresh();
    expect($ticket1->status)->toBe(TicketStatus::New);
    expect($ticket2->status)->toBe(TicketStatus::InProgress);
});

// --- Undo priority change ---

test('undo reverts bulk priority change', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['priority' => TicketPriority::Low]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'priority',
            'priority' => 'critical',
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $ticket->refresh();
    expect($ticket->priority)->toBe(TicketPriority::Low);
});

// --- Undo assign ---

test('undo reverts bulk assign', function () {
    Event::fake([TicketUpdated::class]);

    $assignee = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignee->id]);

    $ticket = createBulkTicket();

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'assign',
            'assignee_id' => $assignee->id,
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    // After assign, ticket has the assignee
    expect(TicketAssignee::where('ticket_id', $ticket->id)->count())->toBe(1);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    // After undo, ticket has no assignees (restored to original state)
    expect(TicketAssignee::where('ticket_id', $ticket->id)->count())->toBe(0);
});

// --- Undo unassign ---

test('undo reverts bulk unassign', function () {
    Event::fake([TicketUpdated::class]);

    $assignee = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignee->id]);

    $ticket = createBulkTicket();
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $assignee->id]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'unassign',
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    // After unassign, no assignees
    expect(TicketAssignee::where('ticket_id', $ticket->id)->count())->toBe(0);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    // After undo, assignee is restored
    expect(TicketAssignee::where('ticket_id', $ticket->id)->where('user_id', $assignee->id)->exists())->toBeTrue();
});

// --- Undo tags ---

test('undo reverts bulk add_tags', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['tags' => ['existing']]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'add_tags',
            'tags' => ['new-tag'],
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $ticket->refresh();
    expect($ticket->tags)->toBe(['existing']);
});

test('undo reverts bulk remove_tags', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['tags' => ['billing', 'urgent']]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'remove_tags',
            'tags' => ['billing'],
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    $ticket->refresh();
    expect($ticket->tags)->toBe(['billing', 'urgent']);
});

// --- Undo guards ---

test('undo rejects already reverted operation', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['status' => TicketStatus::New]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    // First undo
    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    // Second undo rejected
    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Deze bewerking is al ongedaan gemaakt.');
});

test('undo rejects expired operation', function () {
    $bulkOp = BulkOperation::create([
        'organization_id' => $this->org->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
        'expires_at' => now()->subHour(),
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOp->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'De periode om deze bewerking ongedaan te maken is verlopen.');
});

test('undo rejects cross-org operation', function () {
    $otherOrg = Organization::factory()->create();

    $bulkOp = BulkOperation::create([
        'organization_id' => $otherOrg->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
        'expires_at' => now()->addHours(24),
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOp->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

// --- Undo creates activity log ---

test('undo creates activity log entries', function () {
    Event::fake([TicketUpdated::class]);

    $ticket = createBulkTicket(['status' => TicketStatus::New]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    expect(ActivityLog::where('event_type', 'bulk_operation_reverted')->where('ticket_id', $ticket->id)->exists())->toBeTrue();
});

// --- Index ---

test('index returns recent bulk operations', function () {
    BulkOperation::create([
        'organization_id' => $this->org->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
        'expires_at' => now()->addHours(24),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/bulk-operations', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();

    $data = $response->json();
    expect($data)->toHaveCount(1);
    expect($data[0]['operation_type'])->toBe('bulk_update');
});

test('index includes expired but recently created operations', function () {
    $bulkOp = BulkOperation::create([
        'organization_id' => $this->org->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
        'expires_at' => now()->subHour(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/bulk-operations', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    $data = $response->json();
    expect($data)->toHaveCount(1);
    expect($data[0]['can_undo'])->toBeFalse();
});

test('index excludes operations older than 24 hours', function () {
    $bulkOp = BulkOperation::create([
        'organization_id' => $this->org->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
        'expires_at' => now()->subHours(25),
    ]);

    // Backdate created_at beyond the 24-hour window
    BulkOperation::where('id', $bulkOp->id)->update(['created_at' => now()->subHours(25)]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/bulk-operations', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect($response->json())->toHaveCount(0);
});

test('index excludes other organizations operations', function () {
    $otherOrg = Organization::factory()->create();

    BulkOperation::create([
        'organization_id' => $otherOrg->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/bulk-operations', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    expect($response->json())->toHaveCount(0);
});

test('undo skips deleted tickets gracefully', function () {
    Event::fake([TicketUpdated::class]);

    $ticket1 = createBulkTicket(['status' => TicketStatus::New]);
    $ticket2 = createBulkTicket(['status' => TicketStatus::InProgress]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets/bulk', [
            'ticket_ids' => [$ticket1->id, $ticket2->id],
            'action' => 'status',
            'status' => 'closed',
        ], ['X-Organization-Id' => $this->org->id]);

    $bulkOpId = $response->json('bulk_operation_id');

    // Delete one ticket before undo
    $ticket1->delete();

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/bulk-operations/{$bulkOpId}", [], ['X-Organization-Id' => $this->org->id])
        ->assertOk();

    // Surviving ticket should be restored
    $ticket2->refresh();
    expect($ticket2->status)->toBe(TicketStatus::InProgress);
});

test('unauthenticated index returns 401', function () {
    $this->getJson('/api/v1/bulk-operations', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('unauthenticated destroy returns 401', function () {
    $bulkOp = BulkOperation::create([
        'organization_id' => $this->org->id,
        'actor_id' => $this->user->id,
        'actor_name' => $this->user->name,
        'operation_type' => 'bulk_update',
        'action' => 'status',
        'ticket_ids' => ['fake-id'],
        'snapshot' => [],
        'is_undoable' => true,
    ]);

    $this->deleteJson("/api/v1/bulk-operations/{$bulkOp->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});
