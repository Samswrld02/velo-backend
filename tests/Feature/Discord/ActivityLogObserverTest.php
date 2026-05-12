<?php

use App\Jobs\SendDiscordLogJob;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->organization = Organization::factory()->create();

    $this->inbox = Inbox::factory()->for($this->organization)->create([
        'discord_log_webhook_url' => 'https://discord.com/api/webhooks/log/token',
    ]);

    $this->contact = Contact::factory()->for($this->organization)->create();

    $this->ticket = Ticket::factory()->for($this->organization)->create([
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
});

it('dispatches SendDiscordLogJob when an ActivityLog is created', function (): void {
    ActivityLog::create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'ticket_number' => $this->ticket->ticket_number,
        'ticket_subject' => $this->ticket->subject,
        'event_type' => 'status_changed',
        'actor_name' => 'Finn',
        'details' => ['oldStatus' => 'new', 'newStatus' => 'in_progress'],
    ]);

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) {
        return $job->inboxId === $this->inbox->id
            && $job->ticketId === $this->ticket->id
            && $job->eventType === 'status_changed';
    });
});

it('carries actorName into job details from actor_name field', function (): void {
    ActivityLog::create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'ticket_number' => $this->ticket->ticket_number,
        'ticket_subject' => $this->ticket->subject,
        'event_type' => 'priority_changed',
        'actor_name' => 'Finn Bruinzeel',
        'details' => ['oldPriority' => 'normal', 'newPriority' => 'high'],
    ]);

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) {
        return $job->details['actorName'] === 'Finn Bruinzeel';
    });
});

it('handles empty actor_name gracefully', function (): void {
    ActivityLog::create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'ticket_number' => $this->ticket->ticket_number,
        'ticket_subject' => $this->ticket->subject,
        'event_type' => 'reply_sent',
        'actor_name' => '',
        'details' => [],
    ]);

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) {
        return $job->details['actorName'] === '' || $job->details['actorName'] === null;
    });
});

it('dispatches exactly one job per ActivityLog row', function (): void {
    ActivityLog::create([
        'organization_id' => $this->organization->id,
        'inbox_id' => $this->inbox->id,
        'ticket_id' => $this->ticket->id,
        'ticket_number' => $this->ticket->ticket_number,
        'ticket_subject' => $this->ticket->subject,
        'event_type' => 'tag_added',
        'actor_name' => 'Test',
        'details' => ['tagName' => 'VIP'],
    ]);

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, 1);
});
