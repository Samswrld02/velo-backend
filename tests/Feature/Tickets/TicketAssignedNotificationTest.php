<?php

use App\Enums\AppRole;
use App\Events\TicketAssigned;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\TicketAssignedNotification;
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

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->assignableUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->assignableUser->id]);
});

test('assigning a user dispatches TicketAssigned event', function () {
    Event::fake([TicketAssigned::class]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $this->assignableUser->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    Event::assertDispatched(TicketAssigned::class, fn (TicketAssigned $e) => $e->assignee->user_id === $this->assignableUser->id
        && $e->assignedBy->is($this->user)
        && $e->organizationId === $this->org->id);
});

test('assigned user receives TicketAssignedNotification', function () {
    Notification::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $this->assignableUser->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    Notification::assertSentTo($this->assignableUser, TicketAssignedNotification::class);
    Notification::assertNotSentTo($this->user, TicketAssignedNotification::class);
});

test('assigning an already assigned user sends no notification', function () {
    TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);
    Notification::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/assignees", [
            'user_id' => $this->assignableUser->id,
        ], ['X-Organization-Id' => $this->org->id])
        ->assertStatus(422);

    Notification::assertNothingSent();
});

test('TicketAssigned broadcasts on the private channel of the assigned user', function () {
    $assignee = TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);
    $assignee->load(['user', 'ticket']);

    $event = new TicketAssigned($assignee, $this->user, $this->org->id);

    expect($event->broadcastOn())->toHaveCount(1)
        ->and($event->broadcastOn()[0]->name)->toBe("private-user.{$this->assignableUser->id}")
        ->and($event->broadcastAs())->toBe('AssignedTicket')
        ->and($event->broadcastWith())->toBe([
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'subject' => $this->ticket->subject,
        ]);
});

test('assigned mail contains ticket number, subject and link to the ticket', function () {
    $assignee = TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $this->assignableUser->id]);
    $assignee->load(['user', 'ticket']);

    $mail = (new TicketAssignedNotification($assignee, $this->user))->toMail($this->assignableUser);

    $body = implode(' ', $mail->introLines);

    expect($body)->toContain($this->user->name)
        ->and($body)->toContain("ticket {$this->ticket->ticket_number}")
        ->and($body)->toContain($this->ticket->subject)
        ->and($mail->actionUrl)->toBe(config('app.frontend_url')."/tickets/{$this->ticket->id}");
});
