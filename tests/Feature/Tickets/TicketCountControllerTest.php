<?php

use App\Enums\AppRole;
use App\Enums\TicketPriority;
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

    $this->makeTicket = fn (array $attributes = []): Ticket => Ticket::factory()->create(array_merge([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => TicketStatus::New->value,
        'priority' => TicketPriority::Normal->value,
    ], $attributes));
});

test('counts open, mine, unassigned, urgent and per inbox', function () {
    $mine = ($this->makeTicket)(['priority' => TicketPriority::Critical->value]);
    TicketAssignee::create(['ticket_id' => $mine->id, 'user_id' => $this->user->id]);

    ($this->makeTicket)(['status' => TicketStatus::WaitingForCustomer->value, 'priority' => TicketPriority::High->value]);
    ($this->makeTicket)(['status' => TicketStatus::OnHold->value]);

    ($this->makeTicket)(['status' => TicketStatus::Resolved->value]);
    ($this->makeTicket)(['status' => TicketStatus::Closed->value]);

    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    ($this->makeTicket)(['inbox_id' => $otherInbox->id]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/tickets/counts', ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()->assertExactJson([
        'data' => [
            'open' => 4,
            'mine' => 1,
            'unassigned' => 3,
            'urgent' => 2,
            'by_inbox' => [
                $this->inbox->id => 3,
                $otherInbox->id => 1,
            ],
        ],
    ]);
});

test('does not count tickets from another organization', function () {
    ($this->makeTicket)();

    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    Ticket::factory()->count(2)->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
        'status' => TicketStatus::New->value,
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/tickets/counts', ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertJsonPath('data.open', 1);
});

test('returns empty counts when there are no open tickets', function () {
    ($this->makeTicket)(['status' => TicketStatus::Closed->value]);

    $this->actingAs($this->user)
        ->getJson('/api/v1/tickets/counts', ['X-Organization-Id' => $this->org->id])
        ->assertOk()
        ->assertExactJson([
            'data' => ['open' => 0, 'mine' => 0, 'unassigned' => 0, 'urgent' => 0, 'by_inbox' => []],
        ]);
});

test('requires authentication', function () {
    $this->getJson('/api/v1/tickets/counts', ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});
