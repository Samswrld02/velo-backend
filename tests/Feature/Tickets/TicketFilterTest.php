<?php

use App\Enums\AppRole;
use App\Enums\TicketStatus;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketAssignee;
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
});

test('index returns paginated results with data, meta, and links', function () {
    Ticket::factory()->count(3)->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [['id', 'ticket_number', 'subject', 'status', 'priority']],
            'links',
            'meta',
        ])
        ->assertJsonCount(3, 'data');
});

test('filter by inbox_id returns only matching tickets', function () {
    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $otherInbox->id, 'user_id' => $this->user->id]);

    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets?filter[inbox_id]={$this->inbox->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('filter by single status', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::New,
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::Closed,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets?filter[status]=new', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'new');
});

test('filter by multiple statuses', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::New,
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::InProgress,
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::Closed,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets?filter[status]=new,in_progress', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2, 'data');
});

test('filter by assignee_id returns only assigned tickets', function () {
    $assignee = User::factory()->create();

    $assignedTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    TicketAssignee::create(['ticket_id' => $assignedTicket->id, 'user_id' => $assignee->id]);

    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets?filter[assignee_id]={$assignee->id}", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $assignedTicket->id);
});

test('filter by tag returns only matching tickets', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['billing', 'urgent'],
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'tags' => ['support'],
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets?filter[tag]=billing', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('search matches subject', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Invoice problem with payment',
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Password reset request',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets?filter[search]=Invoice', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('search matches requester name', function () {
    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Jan de Vries',
    ]);

    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $contact->id,
        'subject' => 'Some ticket',
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Other ticket',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets?filter[search]=Jan de Vries', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('sort by ticket_number ascending', function () {
    $ticket1 = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    $ticket2 = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets?sort=ticket_number', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['ticket_number'])->toBeLessThan($data[1]['ticket_number']);
});

test('sort by created_at descending is default', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now()->subDay(),
    ]);
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_at' => now(),
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['created_at'])->toBeGreaterThan($data[1]['created_at']);
});

test('index only returns tickets from current organization', function () {
    Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});
