<?php

use App\Enums\AppRole;
use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Events\MessageCreated;
use App\Events\TicketUpdated;
use App\Jobs\SendTicketReplyJob;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketMessage;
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

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
});

// --- Index ---

test('unauthenticated request to index returns 401', function () {
    $this->getJson("/api/v1/tickets/{$this->ticket->id}/messages", ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});

test('user without inbox access cannot read messages', function () {
    $otherUser = User::factory()->create();
    UserRole::create(['user_id' => $otherUser->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $otherUser->id]);

    $this->actingAs($otherUser)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/messages", ['X-Organization-Id' => $this->org->id])
        ->assertForbidden();
});

test('user with inbox access can list messages ordered by created_at', function () {
    $message1 = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Public,
        'body' => 'First message',
    ]);

    $message2 = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => 'Second message',
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/messages", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.id', $message1->id)
        ->assertJsonPath('1.id', $message2->id)
        ->assertJsonStructure([
            '*' => [
                'id', 'ticket_id', 'author_type', 'author_id',
                'visibility', 'body', 'via', 'gmail_message_id',
                'in_reply_to_message_id', 'author', 'created_at',
            ],
        ]);
});

test('cross-org ticket access returns 404 on index', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}/messages", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

// --- Store ---

test('can store an internal note', function () {
    Event::fake([MessageCreated::class]);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>Internal note content</p>',
            'visibility' => 'internal',
            'author_type' => 'agent',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('visibility', 'internal')
        ->assertJsonPath('author_type', 'agent')
        ->assertJsonPath('author_id', $this->user->id);

    expect(TicketMessage::count())->toBe(1);

    Event::assertDispatched(MessageCreated::class, function (MessageCreated $e) {
        return $e->ticketId === $this->ticket->id;
    });
});

test('store does not dispatch SendTicketReplyJob', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>Internal note</p>',
            'visibility' => 'internal',
            'author_type' => 'agent',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    Queue::assertNotPushed(SendTicketReplyJob::class);
});

test('html body is sanitized on store', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>Safe content</p><script>alert("xss")</script><img src="https://example.com/image.png" alt="ok"><div onclick="evil()">click</div>',
            'visibility' => 'public',
            'author_type' => 'agent',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $message = TicketMessage::first();
    expect($message->body)->not->toContain('<script>');
    expect($message->body)->not->toContain('onclick');
    expect($message->body)->toContain('<p>Safe content</p>');
    expect($message->body)->toContain('<img');
});

test('store validation requires body, visibility, author_type', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['body', 'visibility', 'author_type']);
});

test('store on cross-org ticket returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$otherTicket->id}/messages", [
            'body' => '<p>Should fail</p>',
            'visibility' => 'internal',
            'author_type' => 'agent',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('store rejects author_type contact', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>Test</p>',
            'visibility' => 'public',
            'author_type' => 'contact',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['author_type']);
});

test('store validation rejects invalid visibility value', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>Test</p>',
            'visibility' => 'invalid',
            'author_type' => 'agent',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['visibility']);
});

// --- Reply ---

test('can post reply with correct defaults', function () {
    Event::fake([MessageCreated::class, TicketUpdated::class]);
    Queue::fake();

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/reply", [
            'body' => '<p>Reply to customer</p>',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('author_type', 'agent')
        ->assertJsonPath('visibility', 'public')
        ->assertJsonPath('via', 'email')
        ->assertJsonPath('author_id', $this->user->id);

    Queue::assertPushed(SendTicketReplyJob::class, function (SendTicketReplyJob $job) {
        return $job->organizationId === $this->org->id;
    });

    Event::assertDispatched(MessageCreated::class);
    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->action === 'updated');
});

test('reply sets first_response_at when null', function () {
    Queue::fake();

    expect($this->ticket->first_response_at)->toBeNull();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/reply", [
            'body' => '<p>First reply</p>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $this->ticket->refresh();
    expect($this->ticket->first_response_at)->not->toBeNull();
});

test('reply does not overwrite existing first_response_at', function () {
    Queue::fake();

    $originalTime = now()->subHour();
    $this->ticket->update(['first_response_at' => $originalTime]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/reply", [
            'body' => '<p>Another reply</p>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $this->ticket->refresh();
    expect($this->ticket->first_response_at->timestamp)->toBe($originalTime->timestamp);
});

test('reply logs reply_sent to activity_log', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/reply", [
            'body' => '<p>Reply content</p>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $log = ActivityLog::where('event_type', 'reply_sent')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_name)->toBe($this->user->name);
    expect($log->ticket_id)->toBe($this->ticket->id);
    expect($log->organization_id)->toBe($this->org->id);
});

test('reply on cross-org ticket returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$otherTicket->id}/reply", [
            'body' => '<p>Should fail</p>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('reply sanitizes html body', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/reply", [
            'body' => '<p>Clean</p><script>evil()</script><a href="https://example.com">link</a>',
        ], ['X-Organization-Id' => $this->org->id])
        ->assertCreated();

    $message = TicketMessage::first();
    expect($message->body)->not->toContain('<script>');
    expect($message->body)->toContain('<a');
    expect($message->body)->toContain('<p>Clean</p>');
});

test('reply validation requires body', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/reply", [], ['X-Organization-Id' => $this->org->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['body']);
});
