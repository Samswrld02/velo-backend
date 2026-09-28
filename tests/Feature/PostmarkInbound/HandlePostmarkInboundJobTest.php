<?php

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\MessageCreated;
use App\Events\NotificationCreated;
use App\Events\TicketUpdated;
use App\Jobs\ExecuteAutomationRulesJob;
use App\Jobs\HandlePostmarkInboundJob;
use App\Jobs\SendDiscordLogJob;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\EmailBlockPattern;
use App\Models\Inbox;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\EmailBlockPatternService;
use App\Services\SlaService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * Build a fake Postmark inbound email payload.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fakePostmarkPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'From' => '"Jan de Vries" <jan@example.com>',
        'FromName' => 'Jan de Vries',
        'To' => 'support@inbox.example.com',
        'OriginalRecipient' => 'support@inbox.example.com',
        'Subject' => 'Hulp nodig met mijn bestelling',
        'HtmlBody' => '<p>Ik heb een probleem.</p>',
        'TextBody' => 'Ik heb een probleem.',
        'MessageID' => fake()->uuid().'@mail.example.com',
        'Date' => now()->toRfc2822String(),
        'Headers' => [],
        'Attachments' => [],
    ], $overrides);
}

function createPostmarkInbox(?Organization $org = null): Inbox
{
    $org = $org ?? Organization::factory()->create();

    return Inbox::factory()->create([
        'organization_id' => $org->id,
        'email_address' => 'support@inbox.example.com',
        'connection_type' => 'dns',
        'is_active' => true,
    ]);
}

beforeEach(function () {
    Queue::fake([ExecuteAutomationRulesJob::class, SendDiscordLogJob::class]);
    Event::fake([TicketUpdated::class, MessageCreated::class, NotificationCreated::class]);
});

// --- New Ticket Creation ---

test('creates ticket with correct fields for new inbound email', function () {
    $inbox = createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket)->not->toBeNull();
    expect($ticket->status->value)->toBe('new');
    expect($ticket->channel->value)->toBe('email');
    expect($ticket->type->value)->toBe('question');
    expect($ticket->inbox_id)->toBe($inbox->id);
    expect($ticket->organization_id)->toBe($inbox->organization_id);
    expect($ticket->subject)->toBe('Hulp nodig met mijn bestelling');
});

test('creates initial ticket message with correct fields', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['MessageID' => 'test-msg-123@mail.example.com']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::where('gmail_message_id', 'test-msg-123@mail.example.com')->first();
    expect($message)->not->toBeNull();
    expect($message->author_type)->toBe(MessageAuthorType::Contact);
    expect($message->visibility)->toBe(MessageVisibility::Public);
    expect($message->via)->toBe('email');
    expect($message->body)->toContain('Ik heb een probleem.');
});

test('creates new_ticket notification for new ticket', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Notification::count())->toBe(1);
    $notification = Notification::first();
    expect($notification->type)->toBe('new_ticket');
    expect($notification->customer_name)->toBe('Jan de Vries');
});

test('dispatches TicketUpdated event with created action', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    Event::assertDispatched(TicketUpdated::class, function ($event) {
        return $event->action === 'created';
    });
});

test('dispatches MessageCreated event for new ticket', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    Event::assertDispatched(MessageCreated::class);
});

test('dispatches ExecuteAutomationRulesJob with ticket_created', function () {
    $inbox = createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($inbox) {
        return $job->inboxId === $inbox->id && $job->eventType === 'ticket_created';
    });
});

test('dispatches SendDiscordLogJob when discord_log_webhook_url is set', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);

    Inbox::withoutGlobalScopes()->where('id', $inbox->id)->update([
        'discord_log_webhook_url' => 'https://discord.com/api/webhooks/123/abc',
    ]);

    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) use ($inbox) {
        return $job->inboxId === $inbox->id && $job->eventType === 'ticket_created';
    });
});

test('dispatches SendDiscordLogJob for ticket_created via ActivityLog observer', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) {
        return $job->eventType === 'ticket_created';
    });
});

test('dispatches SendDiscordLogJob with customer_replied when reply to existing ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);

    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
        'name' => 'Jan de Vries',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Follow up",
        'From' => 'jan@example.com',
        'FromName' => 'Jan de Vries',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) use ($inbox, $ticket) {
        return $job->inboxId === $inbox->id
            && $job->ticketId === $ticket->id
            && $job->eventType === 'customer_replied'
            && ($job->details['senderName'] ?? null) === 'Jan de Vries';
    });
});

// --- Subject Handling ---

test('strips Re: prefix from new ticket subject', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['Subject' => 'Re: Hulp nodig']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->subject)->toBe('Hulp nodig');
});

test('strips Fwd: prefix from new ticket subject', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['Subject' => 'Fwd: Doorgestuurd bericht']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->subject)->toBe('Doorgestuurd bericht');
});

test('strips FW: prefix from new ticket subject', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['Subject' => 'FW: Doorgestuurd bericht']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->subject)->toBe('Doorgestuurd bericht');
});

test('defaults to (geen onderwerp) when subject is empty', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['Subject' => '']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->subject)->toBe('(geen onderwerp)');
});

// --- Ticket Threading ---

test('threads reply into existing ticket via [Ticket #XXXX] in subject', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Hulp nodig",
        'From' => 'jan@example.com',
        'FromName' => 'Jan de Vries',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $ticket->id)->count())->toBe(1);
});

test('handles Fwd: Re: [Ticket #XXXX] subject pattern', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Fwd: Re: [Ticket #{$ticket->ticket_number}] Oorspronkelijk onderwerp",
        'From' => 'jan@example.com',
        'FromName' => 'Jan de Vries',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $ticket->id)->count())->toBe(1);
});

test('creates new ticket when [Ticket #XXXX] references nonexistent ticket', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload([
        'Subject' => 'Re: [Ticket #99999] Verwijderd ticket',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

test('dispatches message_added automation for reply to existing ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "[Ticket #{$ticket->ticket_number}] Follow up",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) {
        return $job->eventType === 'message_added';
    });
});

test('dispatches TicketUpdated with updated action for reply', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "[Ticket #{$ticket->ticket_number}] Follow up",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    Event::assertDispatched(TicketUpdated::class, function ($event) {
        return $event->action === 'updated';
    });
});

// --- Ticket Reopening ---

// --- Activity Log ---

test('creates ticket_created activity log entry for new inbound email', function () {
    $inbox = createPostmarkInbox();
    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    $log = ActivityLog::where('ticket_id', $ticket->id)->first();

    expect($log)->not->toBeNull();
    expect($log->event_type)->toBe('ticket_created');
    expect($log->actor_name)->toBe('Jan de Vries');
    expect($log->actor_id)->toBeNull();
    expect($log->organization_id)->toBe($inbox->organization_id);
    expect($log->inbox_id)->toBe($inbox->id);
    expect($log->ticket_number)->toBe($ticket->ticket_number);
    expect($log->ticket_subject)->toBe($ticket->subject);
    expect($log->details)->toBe([]);
});

test('creates status_changed activity log entry when reopening closed ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
        'name' => 'Jan de Vries',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'status' => TicketStatus::Closed,
        'closed_at' => now(),
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Gesloten ticket",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $log = ActivityLog::where('ticket_id', $ticket->id)
        ->where('event_type', 'status_changed')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->actor_name)->toBe('Jan de Vries');
    expect($log->actor_id)->toBeNull();
    expect($log->details)->toBe([
        'old_value' => 'Gesloten',
        'new_value' => 'Nieuw',
    ]);
    expect($log->organization_id)->toBe($org->id);
    expect($log->inbox_id)->toBe($inbox->id);
});

test('does not create status_changed activity log when replying to non-closed ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'status' => TicketStatus::New,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Open ticket",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(ActivityLog::where('event_type', 'status_changed')->count())->toBe(0);
});

// --- Ticket Reopening ---

test('reopens closed ticket on reply', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'status' => TicketStatus::Closed,
        'closed_at' => now(),
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Gesloten ticket",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::New);
    expect($ticket->closed_at)->toBeNull();
});

test('resets sla fields when auto-reopening a closed ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);

    SlaPolicy::factory()->create([
        'organization_id' => $org->id,
        'is_active' => true,
        'resolution_time_hours' => 24,
    ]);

    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'status' => TicketStatus::Closed,
        'closed_at' => now()->subDay(),
        'sla_deadline' => now()->subWeek(),
        'sla_breached' => true,
        'sla_warning_sent_at' => now()->subDays(2),
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Issue",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(
        app(EmailBlockPatternService::class),
        app(SlaService::class)
    );

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::New);
    expect($ticket->sla_breached)->toBeFalse();
    expect($ticket->sla_warning_sent_at)->toBeNull();
    expect($ticket->sla_deadline)->not->toBeNull();
});

test('reopens resolved ticket on reply', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'status' => TicketStatus::Resolved,
        'resolved_at' => now(),
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Opgelost ticket",
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::New);
    expect($ticket->resolved_at)->toBeNull();
});

// --- Contact Handling ---

test('creates new contact for unknown sender', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    $payload = fakePostmarkPayload([
        'From' => '"Nieuw Persoon" <nieuw@example.com>',
        'FromName' => 'Nieuw Persoon',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Contact::withoutGlobalScopes()
        ->where('email', 'nieuw@example.com')
        ->where('organization_id', $org->id)
        ->exists()
    )->toBeTrue();
});

test('reuses existing contact for known sender', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $payload = fakePostmarkPayload([
        'From' => 'jan@example.com',
        'FromName' => 'Jan',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Contact::withoutGlobalScopes()->where('email', 'jan@example.com')->count())->toBe(1);
});

test('inherits contact priority for new tickets', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
        'priority' => 'high',
    ]);

    $payload = fakePostmarkPayload([
        'From' => 'jan@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->priority)->toBe(TicketPriority::High);
});

// --- Skip Conditions ---

test('skips email from flagged contact', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    Contact::factory()->flagged()->create([
        'organization_id' => $org->id,
        'email' => 'flagged@example.com',
    ]);

    $payload = fakePostmarkPayload([
        'From' => 'flagged@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
    expect(TicketMessage::count())->toBe(0);
});

test('skips email when inbox not found', function () {
    $payload = fakePostmarkPayload([
        'OriginalRecipient' => 'unknown@nonexistent.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips email when inbox is inactive', function () {
    $org = Organization::factory()->create();
    Inbox::factory()->create([
        'organization_id' => $org->id,
        'email_address' => 'support@inbox.example.com',
        'connection_type' => 'dns',
        'is_active' => false,
    ]);

    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips email with invalid From address', function () {
    createPostmarkInbox();

    $payload = fakePostmarkPayload(['From' => 'not-an-email']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips duplicate email by MessageID', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    TicketMessage::create([
        'ticket_id' => $ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $contact->id,
        'body' => '<p>Original</p>',
        'via' => 'email',
        'visibility' => MessageVisibility::Public,
        'gmail_message_id' => 'duplicate-msg-id@mail.example.com',
    ]);

    $payload = fakePostmarkPayload([
        'From' => 'jan@example.com',
        'MessageID' => 'duplicate-msg-id@mail.example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(TicketMessage::where('gmail_message_id', 'duplicate-msg-id@mail.example.com')->count())->toBe(1);
});

// --- Block Patterns ---

test('skips email when contains block pattern matches', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => 'spam-keyword',
        'match_type' => 'contains',
        'is_active' => true,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => 'This has spam-keyword in it',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips email when starts_with block pattern matches', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => 'jan@example.com',
        'match_type' => 'starts_with',
        'is_active' => true,
    ]);

    $payload = fakePostmarkPayload();

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips email when exact block pattern matches', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    $textToCheck = "jan@example.com\nhulp nodig met mijn bestelling\nik heb een probleem.";

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => $textToCheck,
        'match_type' => 'exact',
        'is_active' => true,
    ]);

    $payload = fakePostmarkPayload([
        'HtmlBody' => null,
        'TextBody' => null,
    ]);

    // Exact match requires full text to match — use a simpler payload
    $payload['From'] = 'jan@example.com';
    $payload['Subject'] = 'Hulp nodig met mijn bestelling';
    $payload['HtmlBody'] = '<p>Ik heb een probleem.</p>';

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    // Exact match on lowercased fromEmail\nsubject\nstrip_tags(body)
    // The isBlocked builds: "jan@example.com\nhulp nodig met mijn bestelling\nik heb een probleem."
    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips email when regex block pattern matches', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => 'no-?reply@',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    $payload = fakePostmarkPayload([
        'From' => 'noreply@example.com',
        'FromName' => 'No Reply',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('does not skip when block pattern is inactive', function () {
    $org = Organization::factory()->create();
    createPostmarkInbox($org);

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => 'spam-keyword',
        'match_type' => 'contains',
        'is_active' => false,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => 'This has spam-keyword in it',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

// --- Body Handling ---

test('prefers HtmlBody over TextBody', function () {
    createPostmarkInbox();

    $payload = fakePostmarkPayload([
        'HtmlBody' => '<p>HTML content</p>',
        'TextBody' => 'Plain text content',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::first();
    expect($message->body)->toBe('<p>HTML content</p>');
});

test('falls back to TextBody when no HtmlBody', function () {
    createPostmarkInbox();

    $payload = fakePostmarkPayload([
        'HtmlBody' => null,
        'TextBody' => "Line one\nLine two",
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::first();
    expect($message->body)->toContain('Line one');
    expect($message->body)->toContain('<br />');
});

test('handles empty body', function () {
    createPostmarkInbox();

    $payload = fakePostmarkPayload([
        'HtmlBody' => null,
        'TextBody' => null,
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket)->not->toBeNull();
    expect($ticket->description)->toBe('');
});

// --- OriginalRecipient ---

test('uses OriginalRecipient for inbox lookup', function () {
    $org = Organization::factory()->create();
    Inbox::factory()->create([
        'organization_id' => $org->id,
        'email_address' => 'real-inbox@example.com',
        'connection_type' => 'dns',
        'is_active' => true,
    ]);

    $payload = fakePostmarkPayload([
        'To' => 'alias@different.com',
        'OriginalRecipient' => 'real-inbox@example.com',
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket)->not->toBeNull();
    expect($ticket->organization_id)->toBe($org->id);
});

// --- Cross-Org Isolation ---

test('does not match ticket number from another organization', function () {
    $org1 = Organization::factory()->create();
    $org2 = Organization::factory()->create();

    createPostmarkInbox($org1);

    $contact2 = Contact::factory()->create([
        'organization_id' => $org2->id,
        'email' => 'other@example.com',
    ]);

    // Ticket in org2
    $org2Ticket = Ticket::factory()->create([
        'inbox_id' => Inbox::factory()->create(['organization_id' => $org2->id])->id,
        'organization_id' => $org2->id,
        'requester_id' => $contact2->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$org2Ticket->ticket_number}] Cross-org test",
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    // Should create a new ticket in org1, not thread into org2's ticket
    expect(Ticket::withoutGlobalScopes()->where('organization_id', $org1->id)->count())->toBe(1);
    expect(Ticket::withoutGlobalScopes()->count())->toBe(2);
});

// --- In-Reply-To Header Threading ---

test('threads reply via In-Reply-To header when subject tag is absent', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $originalMessage = new TicketMessage([
        'ticket_id' => $ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Original message</p>',
        'via' => 'email',
        'rfc_message_id' => '<original-abc@mail.example.com>',
    ]);
    $originalMessage->save();

    $payload = fakePostmarkPayload([
        'Subject' => 'Re: Hulp nodig',
        'From' => 'jan@example.com',
        'FromName' => 'Jan de Vries',
        'Headers' => [
            ['Name' => 'In-Reply-To', 'Value' => '<original-abc@mail.example.com>'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $ticket->id)->count())->toBe(2);
});

test('creates new ticket when In-Reply-To does not match any stored message', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload([
        'Subject' => 'Re: Some topic',
        'Headers' => [
            ['Name' => 'In-Reply-To', 'Value' => '<nonexistent@mail.example.com>'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

test('In-Reply-To does not thread into a different organization', function () {
    $org1 = Organization::factory()->create();
    $inbox1 = createPostmarkInbox($org1);

    $org2 = Organization::factory()->create();
    $inbox2 = Inbox::factory()->create([
        'organization_id' => $org2->id,
        'email_address' => 'other@inbox.example.com',
        'connection_type' => 'dns',
        'is_active' => true,
    ]);
    $contact2 = Contact::factory()->create([
        'organization_id' => $org2->id,
        'email' => 'customer@example.com',
    ]);
    $org2Ticket = Ticket::factory()->create([
        'inbox_id' => $inbox2->id,
        'organization_id' => $org2->id,
        'requester_id' => $contact2->id,
    ]);
    $org2Message = new TicketMessage([
        'ticket_id' => $org2Ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $contact2->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Org2 message</p>',
        'via' => 'email',
        'rfc_message_id' => '<cross-org@mail.example.com>',
    ]);
    $org2Message->save();

    $payload = fakePostmarkPayload([
        'Subject' => 'Re: Some topic',
        'Headers' => [
            ['Name' => 'In-Reply-To', 'Value' => '<cross-org@mail.example.com>'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    // Should create a new ticket in org1, not thread into org2's ticket
    expect(Ticket::withoutGlobalScopes()->where('organization_id', $org1->id)->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $org2Ticket->id)->count())->toBe(1);
});

test('subject tag takes precedence over In-Reply-To header', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket1 = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $ticket2 = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);
    $ticket2Message = new TicketMessage([
        'ticket_id' => $ticket2->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Ticket 2 message</p>',
        'via' => 'email',
        'rfc_message_id' => '<ticket2-msg@mail.example.com>',
    ]);
    $ticket2Message->save();

    // Subject points to ticket1, In-Reply-To points to ticket2
    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket1->ticket_number}] Original subject",
        'From' => 'jan@example.com',
        'FromName' => 'Jan de Vries',
        'Headers' => [
            ['Name' => 'In-Reply-To', 'Value' => '<ticket2-msg@mail.example.com>'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    // Message should be added to ticket1 (subject tag wins)
    expect(TicketMessage::where('ticket_id', $ticket1->id)->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $ticket2->id)->count())->toBe(1);
});

test('creates new ticket normally when In-Reply-To header is absent', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload([
        'Subject' => 'Brand new question',
        'Headers' => [],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->subject)->toBe('Brand new question');
});

// --- Email Date ---

test('sets message created_at from email Date', function () {
    createPostmarkInbox();

    $specificDate = now()->subDays(2)->startOfSecond();
    $payload = fakePostmarkPayload([
        'Date' => $specificDate->toRfc2822String(),
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::first();
    expect($message->created_at->getTimestamp())->toBe($specificDate->getTimestamp());
});

// --- Idempotency ---

test('processing same payload twice creates only one ticket and one message', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['MessageID' => 'idempotent-test-123@mail.example.com']);

    $job1 = new HandlePostmarkInboundJob($payload);
    $job1->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $job2 = new HandlePostmarkInboundJob($payload);
    $job2->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    expect(TicketMessage::where('gmail_message_id', 'idempotent-test-123@mail.example.com')->count())->toBe(1);
});

test('processing same reply payload twice adds only one message to existing ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "[Ticket #{$ticket->ticket_number}] Follow up",
        'From' => 'jan@example.com',
        'MessageID' => 'reply-dedup-456@mail.example.com',
    ]);

    $job1 = new HandlePostmarkInboundJob($payload);
    $job1->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $job2 = new HandlePostmarkInboundJob($payload);
    $job2->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $ticket->id)->count())->toBe(1);
});

test('handles missing MessageID in payload without dedup issues', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload(['MessageID' => null]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket)->not->toBeNull();

    $message = TicketMessage::first();
    expect($message->gmail_message_id)->toBeNull();
});

// --- Error Resilience ---

test('SLA service error propagates but ticket is already persisted', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload();

    $slaService = Mockery::mock(SlaService::class);
    $slaService->shouldReceive('calculateDeadline')
        ->once()
        ->andThrow(new RuntimeException('SLA calculation failed'));

    try {
        (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), $slaService);
    } catch (RuntimeException) {
        // Expected
    }

    // Ticket was created before SLA call, so it persists
    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

// --- failed() Safety Net ---

test('failed() method emits Log::critical with structured context', function () {
    Log::spy();

    $payload = fakePostmarkPayload([
        'From' => 'sender@example.com',
        'OriginalRecipient' => 'support@inbox.example.com',
        'Subject' => 'Important message',
        'MessageID' => 'test-msg-id@mail.example.com',
    ]);

    $job = new HandlePostmarkInboundJob($payload);
    $job->failed(new RuntimeException('Connection timed out'));

    Log::shouldHaveReceived('critical')
        ->once()
        ->withArgs(function (string $message, array $context) {
            return $message === 'HandlePostmarkInboundJob permanently failed'
                && $context['from'] === 'sender@example.com'
                && $context['to'] === 'support@inbox.example.com'
                && $context['subject'] === 'Important message'
                && $context['message_id'] === 'test-msg-id@mail.example.com'
                && $context['error'] === 'Connection timed out';
        });
});

// --- Body Size Guard ---

test('truncates oversized body instead of rejecting', function () {
    createPostmarkInbox();

    $oversizedBody = str_repeat('A', 6 * 1024 * 1024); // 6 MB
    $payload = fakePostmarkPayload([
        'HtmlBody' => $oversizedBody,
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket)->not->toBeNull();

    $message = TicketMessage::first();
    expect(strlen($message->body))->toBeLessThanOrEqual(5 * 1024 * 1024);
});

// --- To Header Fallback ---

// --- RFC Message-ID Extraction ---

test('stores rfc_message_id from Postmark Headers array for new ticket', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload([
        'Headers' => [
            ['Name' => 'Message-ID', 'Value' => '<abc123@mail.gmail.com>'],
            ['Name' => 'X-Mailer', 'Value' => 'Some Mailer'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::first();
    expect($message->rfc_message_id)->toBe('<abc123@mail.gmail.com>');
});

test('stores rfc_message_id from Postmark Headers for reply to existing ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createPostmarkInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
    ]);

    $payload = fakePostmarkPayload([
        'Subject' => "Re: [Ticket #{$ticket->ticket_number}] Follow up",
        'From' => 'jan@example.com',
        'Headers' => [
            ['Name' => 'Message-ID', 'Value' => '<reply456@mail.gmail.com>'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::where('ticket_id', $ticket->id)->first();
    expect($message->rfc_message_id)->toBe('<reply456@mail.gmail.com>');
});

test('sets rfc_message_id to null when no Message-ID in Headers', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload([
        'Headers' => [
            ['Name' => 'X-Mailer', 'Value' => 'Some Mailer'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::first();
    expect($message->rfc_message_id)->toBeNull();
});

test('handles case-insensitive Message-ID header name', function () {
    createPostmarkInbox();
    $payload = fakePostmarkPayload([
        'Headers' => [
            ['Name' => 'message-id', 'Value' => '<lowercase@mail.gmail.com>'],
        ],
    ]);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $message = TicketMessage::first();
    expect($message->rfc_message_id)->toBe('<lowercase@mail.gmail.com>');
});

// --- To Header Fallback ---

test('falls back to To header when OriginalRecipient is absent', function () {
    $org = Organization::factory()->create();
    Inbox::factory()->create([
        'organization_id' => $org->id,
        'email_address' => 'fallback@inbox.example.com',
        'connection_type' => 'dns',
        'is_active' => true,
    ]);

    $payload = fakePostmarkPayload([
        'To' => 'fallback@inbox.example.com',
    ]);
    unset($payload['OriginalRecipient']);

    (new HandlePostmarkInboundJob($payload))->handle(app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket)->not->toBeNull();
    expect($ticket->organization_id)->toBe($org->id);
});
