<?php

use App\Enums\AppRole;
use App\Events\NotificationCreated;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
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

    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $contact->id,
    ]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->getJson('/api/v1/notifications', $this->headers)
        ->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->user)
        ->getJson('/api/v1/notifications')
        ->assertStatus(422);
});

test('non-member organization returns 403', function () {
    $otherOrg = Organization::factory()->create();

    $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', ['X-Organization-Id' => $otherOrg->id])
        ->assertForbidden();
});

// --- Index ---

test('index returns notifications with unread count', function () {
    Event::fake([NotificationCreated::class]);

    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Test 1',
        'ticket_number' => 1001,
        'is_read' => false,
    ]);
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_reply',
        'customer_name' => 'Piet',
        'subject' => 'Test 2',
        'ticket_number' => 1002,
        'is_read' => true,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', $this->headers);

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [['id', 'inbox_id', 'ticket_id', 'type', 'customer_name', 'subject', 'ticket_number', 'is_read', 'created_at']],
            'unread_count',
        ])
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('unread_count', 1);
});

test('index does not return notifications for inaccessible inboxes', function () {
    Event::fake([NotificationCreated::class]);

    // Notification in user's inbox
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Accessible',
        'ticket_number' => 2001,
    ]);

    // Notification in another inbox the user is NOT a member of
    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Piet',
        'subject' => 'Inaccessible',
        'ticket_number' => 2002,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subject', 'Accessible');
});

test('index does not return notifications from another organization', function () {
    Event::fake([NotificationCreated::class]);

    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Own Org',
        'ticket_number' => 3001,
    ]);

    // Notification in another org (user is a member of the inbox there, but different org header)
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Piet',
        'subject' => 'Other Org',
        'ticket_number' => 3002,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', $this->headers);

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

test('index returns notifications ordered by created_at descending', function () {
    Event::fake([NotificationCreated::class]);

    $this->travel(-1)->hours();
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Older',
        'ticket_number' => 4001,
    ]);

    $this->travelBack();
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_reply',
        'customer_name' => 'Piet',
        'subject' => 'Newer',
        'ticket_number' => 4002,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', $this->headers);

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['subject'])->toBe('Newer');
    expect($data[1]['subject'])->toBe('Older');
});

test('index unread_count reflects only unread notifications', function () {
    Event::fake([NotificationCreated::class]);

    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'A',
        'subject' => 'Unread 1',
        'ticket_number' => 5001,
        'is_read' => false,
    ]);
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'B',
        'subject' => 'Unread 2',
        'ticket_number' => 5002,
        'is_read' => false,
    ]);
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'C',
        'subject' => 'Read',
        'ticket_number' => 5003,
        'is_read' => true,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', $this->headers);

    $response->assertOk()
        ->assertJsonPath('unread_count', 2);
});

// --- markRead ---

test('markRead sets is_read to true', function () {
    Event::fake([NotificationCreated::class]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Mark Me',
        'ticket_number' => 6001,
        'is_read' => false,
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/notifications/{$notification->id}/read", [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('is_read', true)
        ->assertJsonPath('id', $notification->id);

    expect($notification->fresh()->is_read)->toBeTrue();
});

test('markRead returns 403 for notification in inaccessible inbox', function () {
    Event::fake([NotificationCreated::class]);

    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    $notification = Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Piet',
        'subject' => 'No Access',
        'ticket_number' => 6002,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/notifications/{$notification->id}/read", [], $this->headers)
        ->assertForbidden();
});

test('markRead returns 404 for notification in another organization', function () {
    Event::fake([NotificationCreated::class]);

    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    $notification = Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Other',
        'subject' => 'Cross Org',
        'ticket_number' => 6003,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/notifications/{$notification->id}/read", [], $this->headers)
        ->assertNotFound();
});

// --- markAllRead ---

test('markAllRead marks all unread notifications as read', function () {
    Event::fake([NotificationCreated::class]);

    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'A',
        'subject' => 'Unread 1',
        'ticket_number' => 7001,
        'is_read' => false,
    ]);
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_reply',
        'customer_name' => 'B',
        'subject' => 'Unread 2',
        'ticket_number' => 7002,
        'is_read' => false,
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/notifications/read-all', [], $this->headers);

    $response->assertOk()
        ->assertJsonPath('unread_count', 0);

    expect(Notification::where('inbox_id', $this->inbox->id)->where('is_read', false)->count())->toBe(0);
});

test('markAllRead does not mark notifications in inaccessible inboxes', function () {
    Event::fake([NotificationCreated::class]);

    // Unread in user's inbox
    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'A',
        'subject' => 'Mine',
        'ticket_number' => 7003,
        'is_read' => false,
    ]);

    // Unread in inaccessible inbox
    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    $inaccessibleNotification = Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'B',
        'subject' => 'Not Mine',
        'ticket_number' => 7004,
        'is_read' => false,
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/v1/notifications/read-all', [], $this->headers)
        ->assertOk();

    expect($inaccessibleNotification->fresh()->is_read)->toBeFalse();
});

// --- Destroy ---

test('destroy deletes notification and returns 204', function () {
    Event::fake([NotificationCreated::class]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Delete Me',
        'ticket_number' => 8001,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/notifications/{$notification->id}", [], $this->headers)
        ->assertNoContent();

    expect(Notification::find($notification->id))->toBeNull();
});

test('destroy returns 403 for notification in inaccessible inbox', function () {
    Event::fake([NotificationCreated::class]);

    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    $notification = Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Piet',
        'subject' => 'No Access',
        'ticket_number' => 8002,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/notifications/{$notification->id}", [], $this->headers)
        ->assertForbidden();
});

test('destroy returns 404 for notification in another organization', function () {
    Event::fake([NotificationCreated::class]);

    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    $notification = Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Other',
        'subject' => 'Cross Org',
        'ticket_number' => 8003,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/notifications/{$notification->id}", [], $this->headers)
        ->assertNotFound();
});

// --- Admin bypass ---

test('admin can access notifications from any inbox', function () {
    Event::fake([NotificationCreated::class]);

    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    // Notification in an inbox the admin is NOT an InboxUser member of
    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Admin Access',
        'ticket_number' => 9001,
        'is_read' => false,
    ]);

    // Admin can mark it read
    $this->actingAs($admin)
        ->patchJson("/api/v1/notifications/{$notification->id}/read", [], $this->headers)
        ->assertOk()
        ->assertJsonPath('is_read', true);

    // Admin can delete it
    $notification2 = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_reply',
        'customer_name' => 'Piet',
        'subject' => 'Admin Delete',
        'ticket_number' => 9002,
    ]);

    $this->actingAs($admin)
        ->deleteJson("/api/v1/notifications/{$notification2->id}", [], $this->headers)
        ->assertNoContent();
});

test('admin index returns notifications from all org inboxes without InboxUser membership', function () {
    Event::fake([NotificationCreated::class]);

    $admin = User::factory()->create();
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);
    // Admin is NOT added as InboxUser

    Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Admin Visible',
        'ticket_number' => 9010,
        'is_read' => false,
    ]);

    // Second inbox in same org — admin should see notifications from both
    $otherInbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);
    Notification::create([
        'inbox_id' => $otherInbox->id,
        'ticket_id' => $otherTicket->id,
        'type' => 'new_reply',
        'customer_name' => 'Piet',
        'subject' => 'Admin Also Visible',
        'ticket_number' => 9011,
        'is_read' => false,
    ]);

    $response = $this->actingAs($admin)
        ->getJson('/api/v1/notifications', $this->headers);

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('unread_count', 2);
});

// --- Event dispatch ---

test('creating a notification dispatches NotificationCreated event', function () {
    Event::fake([NotificationCreated::class]);

    $notification = Notification::create([
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'type' => 'new_ticket',
        'customer_name' => 'Jan',
        'subject' => 'Event Test',
        'ticket_number' => 10001,
    ]);

    Event::assertDispatched(NotificationCreated::class, function ($event) use ($notification) {
        return $event->notificationId === $notification->id
            && $event->inboxId === $notification->inbox_id
            && $event->organizationId === $this->org->id;
    });
});
