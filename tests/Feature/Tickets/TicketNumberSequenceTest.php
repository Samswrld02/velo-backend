<?php

use App\Enums\AppRole;
use App\Events\TicketUpdated;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Event::fake([TicketUpdated::class]);
    Queue::fake();

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

test('first ticket in org gets ticket_number 1', function () {
    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'First ticket',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('ticket_number', 1);
});

test('second ticket in same org gets ticket_number 2', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'First ticket',
        ], ['X-Organization-Id' => $this->org->id]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Second ticket',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('ticket_number', 2);
});

test('two orgs both start ticket_number at 1', function () {
    $orgB = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $orgB->id, 'user_id' => $this->user->id]);

    $inboxB = Inbox::factory()->create(['organization_id' => $orgB->id]);
    InboxUser::create(['inbox_id' => $inboxB->id, 'user_id' => $this->user->id]);

    $contactB = Contact::factory()->create(['organization_id' => $orgB->id]);

    $responseA = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Org A ticket',
        ], ['X-Organization-Id' => $this->org->id]);

    $responseB = $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $inboxB->id,
            'requester_id' => $contactB->id,
            'subject' => 'Org B ticket',
        ], ['X-Organization-Id' => $orgB->id]);

    $responseA->assertCreated()->assertJsonPath('ticket_number', 1);
    $responseB->assertCreated()->assertJsonPath('ticket_number', 1);
});

test('factory-created tickets get sequential numbers per org', function () {
    $ticketA = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $ticketB = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    expect($ticketA->fresh()->ticket_number)->toBe(1)
        ->and($ticketB->fresh()->ticket_number)->toBe(2);
});
