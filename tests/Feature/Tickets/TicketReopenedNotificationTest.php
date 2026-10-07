<?php

use App\Enums\AppRole;
use App\Enums\TicketStatus;
use App\Events\TicketOpened;
use App\Events\TicketUpdated;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\TicketReopenedNotficication;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->createTicket = fn (TicketStatus $status): Ticket => Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'status' => $status,
    ]);

    $this->updateStatus = fn (Ticket $ticket, array $payload) => $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$ticket->id}", $payload, ['X-Organization-Id' => $this->org->id]);
});

test('reopening a closed or resolved ticket dispatches TicketOpened', function (TicketStatus $from, TicketStatus $to) {
    Event::fake([TicketOpened::class, TicketUpdated::class]);
    $ticket = ($this->createTicket)($from);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => User::factory()->create()->id]);

    ($this->updateStatus)($ticket, ['status' => $to->value])->assertOk();

    Event::assertDispatched(TicketOpened::class, fn (TicketOpened $e) => $e->ticket->is($ticket)
        && $e->userInitiator->is($this->user));
})->with([TicketStatus::Closed, TicketStatus::Resolved])
    ->with([TicketStatus::New, TicketStatus::InProgress, TicketStatus::OnHold, TicketStatus::WaitingForCustomer]);

test('moving between open statuses does not dispatch TicketOpened', function (TicketStatus $from, TicketStatus $to) {
    Event::fake([TicketOpened::class, TicketUpdated::class]);
    $ticket = ($this->createTicket)($from);

    ($this->updateStatus)($ticket, ['status' => $to->value])->assertOk();

    Event::assertNotDispatched(TicketOpened::class);
})->with([
    'new to in progress' => [TicketStatus::New, TicketStatus::InProgress],
    'in progress to on hold' => [TicketStatus::InProgress, TicketStatus::OnHold],
    'on hold to waiting for customer' => [TicketStatus::OnHold, TicketStatus::WaitingForCustomer],
]);

test('moving between closed statuses does not dispatch TicketOpened', function (TicketStatus $from, TicketStatus $to) {
    Event::fake([TicketOpened::class, TicketUpdated::class]);
    $ticket = ($this->createTicket)($from);

    ($this->updateStatus)($ticket, ['status' => $to->value])->assertOk();

    Event::assertNotDispatched(TicketOpened::class);
})->with([
    'closed to resolved' => [TicketStatus::Closed, TicketStatus::Resolved],
    'resolved to closed' => [TicketStatus::Resolved, TicketStatus::Closed],
]);

test('updating a closed ticket without status does not dispatch TicketOpened', function () {
    Event::fake([TicketOpened::class, TicketUpdated::class]);
    $ticket = ($this->createTicket)(TicketStatus::Closed);

    ($this->updateStatus)($ticket, ['priority' => 'high'])->assertOk();

    Event::assertNotDispatched(TicketOpened::class);
});

test('all assignees receive TicketReopenedNotficication when a ticket is reopened', function () {
    Notification::fake();
    $ticket = ($this->createTicket)(TicketStatus::Closed);

    $firstAssignee = User::factory()->create();
    $secondAssignee = User::factory()->create();
    $notAssigned = User::factory()->create();
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $firstAssignee->id]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $secondAssignee->id]);

    ($this->updateStatus)($ticket, ['status' => TicketStatus::InProgress->value])->assertOk();

    Notification::assertSentTo([$firstAssignee, $secondAssignee], TicketReopenedNotficication::class);
    Notification::assertNotSentTo($notAssigned, TicketReopenedNotficication::class);
});

test('reopening a ticket clears resolved_at and closed_at', function () {
    Event::fake([TicketOpened::class, TicketUpdated::class]);
    $ticket = ($this->createTicket)(TicketStatus::Closed);
    $ticket->update(['resolved_at' => now(), 'closed_at' => now()]);

    ($this->updateStatus)($ticket, ['status' => TicketStatus::InProgress->value])->assertOk();

    $ticket->refresh();
    expect($ticket->resolved_at)->toBeNull()
        ->and($ticket->closed_at)->toBeNull();
});

test('TicketOpened broadcasts on the private channel of every assignee', function () {
    $ticket = ($this->createTicket)(TicketStatus::InProgress);
    $firstAssignee = User::factory()->create();
    $secondAssignee = User::factory()->create();

    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $firstAssignee->id]);
    TicketAssignee::create(['ticket_id' => $ticket->id, 'user_id' => $secondAssignee->id]);

    $event = new TicketOpened($ticket, $this->user);

    $channelNames = collect($event->broadcastOn())->pluck('name')->all();

    expect($channelNames)->toBe([
        "private-user.{$firstAssignee->id}",
        "private-user.{$secondAssignee->id}",
    ])
        ->and($event->broadcastAs())->toBe('AssignedTicket')
        ->and($event->broadcastWith())->toMatchArray([
            'ticket_id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
        ]);
});

test('reopened mail contains subject, initiator and link to the ticket', function () {
    $ticket = ($this->createTicket)(TicketStatus::InProgress);
    $assignee = User::factory()->create();

    $mail = (new TicketReopenedNotficication($this->user, $ticket))->toMail($assignee);

    $body = implode(' ', $mail->introLines);

    expect($body)->toContain($ticket->subject)
        ->and($body)->toContain($this->user->name)
        ->and($mail->actionUrl)->toBe(config('app.frontend_url')."/tickets/{$ticket->id}");
});

test('reopening a ticket without assignees does not dispatch TicketOpened', function () {
    Event::fake([TicketOpened::class, TicketUpdated::class]);
    $ticket = ($this->createTicket)(TicketStatus::Closed);

    ($this->updateStatus)($ticket, ['status' => TicketStatus::InProgress->value])->assertOk();

    Event::assertNotDispatched(TicketOpened::class);
});
