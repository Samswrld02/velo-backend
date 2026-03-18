<?php

use App\Enums\AppRole;
use App\Jobs\SendDiscordLogJob;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake([SendDiscordLogJob::class]);

    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->for($this->org)->create();
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->for($this->org)->create();
    $this->ticket = Ticket::factory()->for($this->org)->create([
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

it('returns 401 for unauthenticated request', function (): void {
    $this->postJson('/api/v1/discord-log', [
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'ticket_number' => $this->ticket->ticket_number,
        'ticket_subject' => $this->ticket->subject,
        'event_type' => 'status_changed',
        'actor_name' => 'Test User',
    ], $this->headers)->assertUnauthorized();
});

it('returns 422 for missing required fields', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/discord-log', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inbox_id', 'ticket_id', 'ticket_number', 'ticket_subject', 'event_type', 'actor_name']);
});

it('returns 422 for invalid event_type', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/discord-log', [
            'inbox_id' => $this->inbox->id,
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'ticket_subject' => $this->ticket->subject,
            'event_type' => 'invalid_event',
            'actor_name' => 'Test User',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['event_type']);
});

it('returns 422 for inbox from different organization', function (): void {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->for($otherOrg)->create();

    $this->actingAs($this->user)
        ->postJson('/api/v1/discord-log', [
            'inbox_id' => $otherInbox->id,
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'ticket_subject' => $this->ticket->subject,
            'event_type' => 'status_changed',
            'actor_name' => 'Test User',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inbox_id']);
});

it('stores activity log and dispatches job for valid request', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/discord-log', [
            'inbox_id' => $this->inbox->id,
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'ticket_subject' => $this->ticket->subject,
            'event_type' => 'status_changed',
            'actor_name' => 'Test User',
            'details' => ['oldStatus' => 'new', 'newStatus' => 'in_progress'],
        ], $this->headers)
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(ActivityLog::count())->toBe(1);

    $log = ActivityLog::first();
    expect($log->organization_id)->toBe($this->org->id);
    expect($log->inbox_id)->toBe($this->inbox->id);
    expect($log->ticket_id)->toBe($this->ticket->id);
    expect($log->event_type)->toBe('status_changed');
    expect($log->actor_name)->toBe('Test User');
    expect($log->details)->toBe(['oldStatus' => 'new', 'newStatus' => 'in_progress']);

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) {
        return $job->inboxId === $this->inbox->id
            && $job->ticketId === $this->ticket->id
            && $job->eventType === 'status_changed'
            && $job->details['actorName'] === 'Test User';
    });
});

it('stores activity log with empty details when not provided', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/discord-log', [
            'inbox_id' => $this->inbox->id,
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'ticket_subject' => $this->ticket->subject,
            'event_type' => 'ticket_created',
            'actor_name' => 'System',
        ], $this->headers)
        ->assertOk();

    $log = ActivityLog::first();
    expect($log->details)->toBe([]);
});

it('sets organization_id from current org context', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/v1/discord-log', [
            'inbox_id' => $this->inbox->id,
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'ticket_subject' => $this->ticket->subject,
            'event_type' => 'reply_sent',
            'actor_name' => 'Agent',
        ], $this->headers)
        ->assertOk();

    expect(ActivityLog::first()->organization_id)->toBe($this->org->id);
});
