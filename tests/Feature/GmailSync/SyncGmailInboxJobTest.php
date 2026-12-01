<?php

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Events\MessageCreated;
use App\Events\NotificationCreated;
use App\Events\TicketUpdated;
use App\Jobs\ExecuteAutomationRulesJob;
use App\Jobs\SendDiscordLogJob;
use App\Jobs\SyncGmailInboxJob;
use App\Models\Contact;
use App\Models\EmailBlockPattern;
use App\Models\Inbox;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\EmailBlockPatternService;
use App\Services\GmailRateLimitedException;
use App\Services\GmailService;
use App\Services\SlaService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/**
 * Build a fake Gmail API message payload.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fakeGmailMessage(array $overrides = []): array
{
    $defaults = [
        'id' => 'msg-'.fake()->unique()->uuid(),
        'threadId' => 'thread-'.fake()->uuid(),
        'labelIds' => ['INBOX'],
        'snippet' => 'Test snippet',
        'internalDate' => (string) now()->subHour()->getTimestampMs(),
        'payload' => [
            'mimeType' => 'text/html',
            'headers' => [
                ['name' => 'From', 'value' => 'Jan de Vries <jan@example.com>'],
                ['name' => 'Subject', 'value' => 'Test onderwerp'],
                ['name' => 'To', 'value' => 'inbox@test.com'],
                ['name' => 'Date', 'value' => now()->toRfc2822String()],
            ],
            'body' => [
                'data' => base64_encode('<p>Hello world</p>'),
            ],
            'parts' => [],
        ],
    ];

    return array_replace_recursive($defaults, $overrides);
}

/**
 * Build the fake Gmail API HTTP responses for a set of messages.
 *
 * @param  list<array<string, mixed>>  $messages
 * @return array<string, Response|PromiseInterface>
 */
function fakeGmailApiResponses(array $messages, string $historyId = '12345'): array
{
    $messageList = array_map(fn ($m) => ['id' => $m['id'], 'threadId' => $m['threadId']], $messages);

    // Mirrors the real Gmail API: messages.list has no historyId,
    // the mailbox's current historyId only comes from users.getProfile.
    $responses = [
        'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response([
            'emailAddress' => 'inbox@test.com',
            'historyId' => $historyId,
        ]),
        'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response([
            'messages' => $messageList,
        ]),
    ];

    foreach ($messages as $message) {
        $responses["gmail.googleapis.com/gmail/v1/users/me/messages/{$message['id']}?*"] = Http::response($message);
    }

    return $responses;
}

function createGmailInboxWithHistoryId(?Organization $org = null, string $historyId = '99999'): Inbox
{
    $org = $org ?? Organization::factory()->create();

    return Inbox::factory()->gmail()->create([
        'organization_id' => $org->id,
        'gmail_credentials' => [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'connected' => true,
            'history_id' => $historyId,
        ],
    ]);
}

/**
 * Build fake Gmail History API responses.
 *
 * @param  list<string>  $messageIds
 */
function fakeGmailHistoryApiResponse(array $messageIds, string $historyId = '100000'): array
{
    $history = [];
    if (! empty($messageIds)) {
        $messagesAdded = array_map(fn ($id) => ['message' => ['id' => $id]], $messageIds);
        $history[] = ['messagesAdded' => $messagesAdded];
    }

    return [
        'gmail.googleapis.com/gmail/v1/users/me/history?*' => Http::response([
            'history' => $history,
            'historyId' => $historyId,
        ]),
    ];
}

function createGmailInbox(?Organization $org = null): Inbox
{
    $org = $org ?? Organization::factory()->create();

    return Inbox::factory()->gmail()->create([
        'organization_id' => $org->id,
        'gmail_credentials' => [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'connected' => true,
        ],
    ]);
}

function runSync(Inbox $inbox): void
{
    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));
}

beforeEach(function () {
    Queue::fake([ExecuteAutomationRulesJob::class, SendDiscordLogJob::class]);
    Event::fake([TicketUpdated::class, MessageCreated::class]);
    Sleep::fake();
});

// --- Inbox Selection ---

test('syncs all active Gmail inboxes when inboxId is null', function () {
    $inbox1 = createGmailInbox();
    $inbox2 = createGmailInbox();

    $msg1 = fakeGmailMessage(['id' => 'msg-1', 'threadId' => 'thread-1']);
    $msg2 = fakeGmailMessage(['id' => 'msg-2', 'threadId' => 'thread-2']);

    Http::fake(array_merge(
        fakeGmailApiResponses([$msg1, $msg2]),
        ['oauth2.googleapis.com/*' => Http::response(['access_token' => 'new', 'expires_in' => 3600])],
    ));

    (new SyncGmailInboxJob)->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    // Both inboxes get same 2 messages, but gmail_message_id is globally unique,
    // so dedup skips the second inbox's copies. 2 tickets total.
    expect(Ticket::withoutGlobalScopes()->count())->toBe(2);

    // Verify both inboxes had last_synced_at updated
    expect(Inbox::withoutGlobalScopes()->whereNotNull('last_synced_at')->count())->toBe(2);
});

test('syncs only specified inbox when inboxId provided', function () {
    $org = Organization::factory()->create();
    $inbox1 = createGmailInbox($org);
    $inbox2 = createGmailInbox($org);

    $msg = fakeGmailMessage();

    Http::fake(array_merge(
        fakeGmailApiResponses([$msg]),
        ['oauth2.googleapis.com/*' => Http::response(['access_token' => 'new', 'expires_in' => 3600])],
    ));

    (new SyncGmailInboxJob($inbox1->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $inbox1->id)->count())->toBe(1);
    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $inbox2->id)->count())->toBe(0);
});

test('skips inactive inboxes', function () {
    $inbox = Inbox::factory()->gmail()->inactive()->create([
        'gmail_credentials' => [
            'access_token' => 'test',
            'refresh_token' => 'test',
            'expires_at' => now()->addHour()->getTimestampMs(),
        ],
    ]);

    Http::fake();

    (new SyncGmailInboxJob)->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Http::assertNothingSent();
});

test('skips non-Gmail inboxes', function () {
    Inbox::factory()->create([
        'connection_type' => 'dns',
        'is_active' => true,
    ]);

    Http::fake();

    (new SyncGmailInboxJob)->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Http::assertNothingSent();
});

// --- Contact Handling ---

test('creates new contact for unknown sender', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage([
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'Nieuw Persoon <nieuw@example.com>'],
                ['name' => 'Subject', 'value' => 'Hallo'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Content</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Contact::withoutGlobalScopes()
        ->where('email', 'nieuw@example.com')
        ->where('organization_id', $inbox->organization_id)
        ->exists()
    )->toBeTrue();
});

test('skips email if contact is flagged', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    $contact = Contact::factory()->flagged()->create([
        'organization_id' => $org->id,
        'email' => 'flagged@example.com',
    ]);

    $msg = fakeGmailMessage([
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'flagged@example.com'],
                ['name' => 'Subject', 'value' => 'Blocked'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Content</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

// --- Block Patterns ---

test('skips email if block pattern matches (contains)', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => 'spam-keyword',
        'match_type' => 'contains',
        'is_active' => true,
    ]);

    $msg = fakeGmailMessage([
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'sender@example.com'],
                ['name' => 'Subject', 'value' => 'This has spam-keyword in it'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Content</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('skips email if block pattern matches (regex)', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    EmailBlockPattern::create([
        'organization_id' => $org->id,
        'pattern' => 'no-?reply@',
        'match_type' => 'regex',
        'is_active' => true,
    ]);

    $msg = fakeGmailMessage([
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'noreply@example.com'],
                ['name' => 'Subject', 'value' => 'Auto reply'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Content</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

// --- Ticket Creation ---

test('creates new ticket for new thread', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage(['threadId' => 'unique-thread-123']);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->where('gmail_thread_id', 'unique-thread-123')->first();
    expect($ticket)->not->toBeNull();
    expect($ticket->channel->value)->toBe('email');
    expect($ticket->status->value)->toBe('new');
    expect($ticket->inbox_id)->toBe($inbox->id);
});

test('does not consume a ticket number when creating the ticket fails', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    Ticket::factory()->createQuietly([
        'organization_id' => $org->id,
        'inbox_id' => $inbox->id,
        'ticket_number' => 1,
    ]);

    $msg = fakeGmailMessage(['threadId' => 'conflicting-thread']);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $nextTicketNumber = DB::table('ticket_number_sequences')
        ->where('organization_id', $org->id)
        ->value('next_val');

    expect(Ticket::withoutGlobalScopes()->where('gmail_thread_id', 'conflicting-thread')->exists())->toBeFalse();
    expect($nextTicketNumber)->toBe(1);
});

test('stores a description larger than 64 KB on the ticket', function () {
    $inbox = createGmailInbox();
    $largeBody = '<p>'.str_repeat('a', 70_000).'</p>';
    $msg = fakeGmailMessage([
        'threadId' => 'large-body-thread',
        'payload' => ['body' => ['data' => base64_encode($largeBody)]],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->where('gmail_thread_id', 'large-body-thread')->first();

    expect($ticket)->not->toBeNull();
    expect(strlen($ticket->description))->toBeGreaterThan(65_535);
});

test('reuses existing ticket for same thread', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'existing-thread',
    ]);

    $msg = fakeGmailMessage([
        'id' => 'new-msg-id',
        'threadId' => 'existing-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'jan@example.com'],
                ['name' => 'Subject', 'value' => 'Follow up'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Follow up</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
    expect(TicketMessage::where('ticket_id', $ticket->id)->count())->toBe(1);
});

test('stores only the new text of a reply to an existing ticket, without the quoted thread', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'existing-thread',
    ]);

    $msg = fakeGmailMessage([
        'id' => 'reply-msg-id',
        'threadId' => 'existing-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'jan@example.com'],
                ['name' => 'Subject', 'value' => 'Re: Test onderwerp'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<div>Bedankt, het werkt nu!</div><div class="gmail_quote"><div class="gmail_attr">Op ma 1 dec 2026 schreef Support:</div><blockquote class="gmail_quote">Onze vorige reactie</blockquote></div>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    runSync($inbox);

    $ticketMessage = TicketMessage::where('gmail_message_id', 'reply-msg-id')->first();
    expect($ticketMessage->ticket_id)->toBe($ticket->id)
        ->and($ticketMessage->body)->toContain('Bedankt, het werkt nu!')
        ->and($ticketMessage->body)->not->toContain('Onze vorige reactie');
});

test('keeps the quoted content of the first message of a new ticket', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage([
        'id' => 'forwarded-msg-id',
        'payload' => [
            'body' => ['data' => base64_encode('<div>Zie hieronder</div><div class="gmail_quote">---------- Forwarded message ---------<br>Het doorgestuurde probleem</div>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    runSync($inbox);

    $ticketMessage = TicketMessage::where('gmail_message_id', 'forwarded-msg-id')->first();
    expect($ticketMessage->body)->toContain('Het doorgestuurde probleem')
        ->and($ticketMessage->ticket->description)->toContain('Het doorgestuurde probleem');
});

// --- Message Creation ---

test('creates TicketMessage with correct fields', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage(['id' => 'unique-msg-123']);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticketMessage = TicketMessage::where('gmail_message_id', 'unique-msg-123')->first();
    expect($ticketMessage)->not->toBeNull();
    expect($ticketMessage->author_type)->toBe(MessageAuthorType::Contact);
    expect($ticketMessage->via)->toBe('email');
    expect($ticketMessage->visibility)->toBe(MessageVisibility::Public);
});

test('sets message created_at from email internalDate', function () {
    $inbox = createGmailInbox();
    // Use a round second to avoid millisecond precision issues with SQLite
    $specificTime = now()->subHours(3)->startOfSecond();

    $msg = fakeGmailMessage([
        'internalDate' => (string) $specificTime->getTimestampMs(),
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticketMessage = TicketMessage::where('gmail_message_id', $msg['id'])->first();
    expect($ticketMessage->created_at->getTimestamp())->toBe($specificTime->getTimestamp());
});

// --- Notifications ---

test('creates Notification only for new tickets', function () {
    Event::fake([TicketUpdated::class, MessageCreated::class, NotificationCreated::class]);

    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'existing-thread',
    ]);

    // First message (new thread) — should create notification
    $msg1 = fakeGmailMessage([
        'id' => 'new-thread-msg',
        'threadId' => 'brand-new-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'klant@example.com'],
                ['name' => 'Subject', 'value' => 'Nieuw ticket'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Nieuw</p>')],
        ],
    ]);

    // Second message (existing thread) — should NOT create notification
    $msg2 = fakeGmailMessage([
        'id' => 'followup-msg',
        'threadId' => 'existing-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'jan@example.com'],
                ['name' => 'Subject', 'value' => 'Follow up'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Follow up</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg1, $msg2]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Notification::count())->toBe(1);
    expect(Notification::first()->type)->toBe('new_ticket');
});

// --- Job Dispatches ---

test('dispatches ExecuteAutomationRulesJob with ticket_created for new tickets', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) use ($inbox) {
        return $job->inboxId === $inbox->id && $job->eventType === 'ticket_created';
    });
});

test('dispatches ExecuteAutomationRulesJob with message_added for follow-ups', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'existing-thread',
    ]);

    $msg = fakeGmailMessage([
        'threadId' => 'existing-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'jan@example.com'],
                ['name' => 'Subject', 'value' => 'Follow up'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Follow up</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Queue::assertPushed(ExecuteAutomationRulesJob::class, function ($job) {
        return $job->eventType === 'message_added';
    });
});

test('dispatches SendDiscordLogJob when discord_log_webhook_url is set', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    Inbox::withoutGlobalScopes()->where('id', $inbox->id)->update([
        'discord_log_webhook_url' => 'https://discord.com/api/webhooks/123/abc',
    ]);
    $inbox->refresh();

    $msg = fakeGmailMessage();

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) use ($inbox) {
        return $job->inboxId === $inbox->id && $job->eventType === 'ticket_created';
    });
});

test('dispatches SendDiscordLogJob for ticket_created via ActivityLog observer', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) {
        return $job->eventType === 'ticket_created';
    });
});

test('dispatches SendDiscordLogJob with customer_replied when reply to existing ticket', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
        'name' => 'Jan de Vries',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'existing-thread',
    ]);

    $msg = fakeGmailMessage([
        'id' => 'reply-msg-id',
        'threadId' => 'existing-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'Jan de Vries <jan@example.com>'],
                ['name' => 'Subject', 'value' => 'Re: Follow up'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Follow up reply</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    app()->terminate();

    Queue::assertPushed(SendDiscordLogJob::class, function ($job) use ($inbox, $ticket) {
        return $job->inboxId === $inbox->id
            && $job->ticketId === $ticket->id
            && $job->eventType === 'customer_replied'
            && ($job->details['senderName'] ?? null) === 'Jan de Vries';
    });
});

// --- Dedup & SENT Skip ---

test('skips SENT-only messages from inbox own address', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    $msg = fakeGmailMessage([
        'labelIds' => ['SENT'],
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => $inbox->email_address],
                ['name' => 'Subject', 'value' => 'Outbound'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Outbound</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

test('updates existing message body when cid: references found', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    $ticket = Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'thread-with-images',
    ]);

    $existingMessage = TicketMessage::create([
        'ticket_id' => $ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $contact->id,
        'body' => '<img src="cid:image001@domain">',
        'via' => 'email',
        'visibility' => MessageVisibility::Public,
        'gmail_message_id' => 'msg-with-cid',
    ]);

    $msg = fakeGmailMessage([
        'id' => 'msg-with-cid',
        'threadId' => 'thread-with-images',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'jan@example.com'],
                ['name' => 'Subject', 'value' => 'With image'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Updated body without cid</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $existingMessage->refresh();
    expect($existingMessage->body)->toContain('Updated body without cid');
    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

// --- Inbox Update ---

test('updates last_synced_at on inbox', function () {
    $inbox = createGmailInbox();

    Http::fake([
        'gmail.googleapis.com/*' => Http::response(['messages' => []]),
    ]);

    expect($inbox->last_synced_at)->toBeNull();

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $inbox->refresh();
    expect($inbox->last_synced_at)->not->toBeNull();
});

// --- Error Resilience ---

test('continues processing remaining inboxes after one fails', function () {
    $org1 = Organization::factory()->create();
    $org2 = Organization::factory()->create();

    // Inbox1 will fail — invalid credentials
    $inbox1 = Inbox::factory()->gmail()->create([
        'organization_id' => $org1->id,
        'gmail_credentials' => [
            'access_token' => 'bad-token',
            'refresh_token' => 'bad-refresh',
            'expires_at' => now()->subHour()->getTimestampMs(), // expired
        ],
    ]);

    // Inbox2 has valid credentials
    $inbox2 = createGmailInbox($org2);

    $msg = fakeGmailMessage();

    Http::fake(array_merge(
        fakeGmailApiResponses([$msg]),
        [
            // Token refresh for inbox1 will fail
            'oauth2.googleapis.com/token' => Http::sequence()
                ->push(['error' => 'invalid_grant'], 400)
                ->push(['access_token' => 'good-token', 'expires_in' => 3600]),
        ],
    ));

    (new SyncGmailInboxJob)->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    // Inbox2 should still have processed messages
    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $inbox2->id)->count())->toBe(1);
});

// --- Broadcast Events ---

test('dispatches TicketUpdated(created) for new tickets', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Event::assertDispatched(TicketUpdated::class, function ($event) {
        return $event->action === 'created';
    });
});

test('dispatches MessageCreated for new messages', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Event::assertDispatched(MessageCreated::class);
});

test('dispatches TicketUpdated(updated) for follow-up messages', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);
    $contact = Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'jan@example.com',
    ]);

    Ticket::factory()->create([
        'inbox_id' => $inbox->id,
        'organization_id' => $org->id,
        'requester_id' => $contact->id,
        'gmail_thread_id' => 'existing-thread',
    ]);

    $msg = fakeGmailMessage([
        'threadId' => 'existing-thread',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'jan@example.com'],
                ['name' => 'Subject', 'value' => 'Follow up'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Follow up</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    Event::assertDispatched(TicketUpdated::class, function ($event) {
        return $event->action === 'updated';
    });
});

// --- Contact Priority Inheritance ---

test('inherits contact priority for new tickets', function () {
    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    Contact::factory()->create([
        'organization_id' => $org->id,
        'email' => 'vip@example.com',
        'priority' => 'high',
    ]);

    $msg = fakeGmailMessage([
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'vip@example.com'],
                ['name' => 'Subject', 'value' => 'VIP request'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Important</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticket = Ticket::withoutGlobalScopes()->first();
    expect($ticket->priority->value)->toBe('high');
});

// --- last_synced_at Regression ---

function failingGmailServiceMock(array $fetchedMessages, string $historyId = '600001'): GmailService
{
    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('fetchMessages')->andReturn(['messages' => $fetchedMessages, 'historyId' => $historyId]);
    $gmailService->shouldReceive('fetchHistory')->andReturn(['messageIds' => [], 'historyId' => $historyId]);
    $gmailService->shouldReceive('extractMessageBody')->andThrow(new RuntimeException('Processing error'));

    return $gmailService;
}

// --- Failed messages ---

test('persists history_id even when a message fails and remembers the message for a retry', function () {
    $inbox = createGmailInbox();
    $failingMsg = fakeGmailMessage(['id' => 'fail-hist-msg']);

    (new SyncGmailInboxJob($inbox->id))->handle(failingGmailServiceMock([$failingMsg]), app(EmailBlockPatternService::class), app(SlaService::class));

    $credentials = $inbox->refresh()->gmail_credentials;
    expect($credentials['history_id'])->toBe('600001');
    expect($credentials['retry_message_ids'])->toBe(['fail-hist-msg' => 1]);
});

test('sets last_synced_at to now even when a message fails', function () {
    $this->freezeTime();
    $inbox = createGmailInbox();

    (new SyncGmailInboxJob($inbox->id))->handle(failingGmailServiceMock([fakeGmailMessage()]), app(EmailBlockPatternService::class), app(SlaService::class));

    expect($inbox->refresh()->last_synced_at->getTimestamp())->toBe(now()->getTimestamp());
});

test('retries a failed message on the next run and forgets it once it succeeds', function () {
    $inbox = createGmailInboxWithHistoryId();
    $msg = fakeGmailMessage(['id' => 'retry-msg', 'threadId' => 'retry-thread']);
    $inbox->update(['gmail_credentials' => [...$inbox->gmail_credentials, 'retry_message_ids' => ['retry-msg' => 1]]]);
    Http::fake([
        ...fakeGmailHistoryApiResponse([]),
        'gmail.googleapis.com/gmail/v1/users/me/messages/retry-msg?*' => Http::response($msg),
    ]);

    runSync($inbox);

    expect(Ticket::withoutGlobalScopes()->where('gmail_thread_id', 'retry-thread')->exists())->toBeTrue();
    expect($inbox->refresh()->gmail_credentials)->not->toHaveKey('retry_message_ids');
});

test('counts another attempt when a retried message fails again', function () {
    $inbox = createGmailInboxWithHistoryId();
    $inbox->update(['gmail_credentials' => [...$inbox->gmail_credentials, 'retry_message_ids' => ['retry-msg' => 1]]]);
    $gmailService = failingGmailServiceMock([]);
    $gmailService->shouldReceive('fetchFullMessage')->with('test-token', 'retry-msg')->andReturn(fakeGmailMessage(['id' => 'retry-msg']));

    (new SyncGmailInboxJob($inbox->id))->handle($gmailService, app(EmailBlockPatternService::class), app(SlaService::class));

    expect($inbox->refresh()->gmail_credentials['retry_message_ids'])->toBe(['retry-msg' => 2]);
});

test('gives up on a failed message after three attempts', function () {
    $inbox = createGmailInboxWithHistoryId();
    $inbox->update(['gmail_credentials' => [...$inbox->gmail_credentials, 'retry_message_ids' => ['retry-msg' => 2]]]);
    $gmailService = failingGmailServiceMock([]);
    $gmailService->shouldReceive('fetchFullMessage')->with('test-token', 'retry-msg')->andReturn(fakeGmailMessage(['id' => 'retry-msg']));

    (new SyncGmailInboxJob($inbox->id))->handle($gmailService, app(EmailBlockPatternService::class), app(SlaService::class));

    expect($inbox->refresh()->gmail_credentials)->not->toHaveKey('retry_message_ids');
});

test('counts an attempt when a retried message cannot be fetched', function () {
    $inbox = createGmailInboxWithHistoryId();
    $inbox->update(['gmail_credentials' => [...$inbox->gmail_credentials, 'retry_message_ids' => ['gone-msg' => 1]]]);
    Http::fake([
        ...fakeGmailHistoryApiResponse([]),
        'gmail.googleapis.com/gmail/v1/users/me/messages/gone-msg?*' => Http::response([], 404),
    ]);

    runSync($inbox);

    expect($inbox->refresh()->gmail_credentials['retry_message_ids'])->toBe(['gone-msg' => 2]);
});

// --- Rate limiting ---

test('stores rate_limited_until and stops the inbox run on a 429', function () {
    $inbox = createGmailInbox();
    Http::fake(['gmail.googleapis.com/*' => Http::response(
        ['error' => ['code' => 429, 'message' => 'User-rate limit exceeded.  Retry after 2030-01-01T10:00:00.000Z']], 429
    )]);

    runSync($inbox);

    expect($inbox->refresh()->gmail_credentials['rate_limited_until'])->toBe('2030-01-01T10:00:00+00:00');
});

test('skips an inbox while rate_limited_until is in the future', function () {
    $inbox = createGmailInbox();
    $inbox->update(['gmail_credentials' => [...$inbox->gmail_credentials, 'rate_limited_until' => now()->addMinutes(10)->toIso8601String()]]);
    Http::fake();

    runSync($inbox);

    Http::assertNothingSent();
});

test('syncs again and clears rate_limited_until once it has passed', function () {
    $inbox = createGmailInbox();
    $inbox->update(['gmail_credentials' => [...$inbox->gmail_credentials, 'rate_limited_until' => now()->subMinute()->toIso8601String()]]);
    Http::fake(fakeGmailApiResponses([fakeGmailMessage()]));

    runSync($inbox);

    expect($inbox->refresh()->gmail_credentials)->not->toHaveKey('rate_limited_until');
    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $inbox->id)->count())->toBe(1);
});

test('a 429 on a single message aborts the run without creating tickets', function () {
    $inbox = createGmailInbox();
    $okMessage = fakeGmailMessage();
    $limitedMessage = fakeGmailMessage();
    Http::fake([
        ...fakeGmailApiResponses([$okMessage]),
        "gmail.googleapis.com/gmail/v1/users/me/messages/{$limitedMessage['id']}?*" => Http::response(['error' => ['code' => 429]], 429),
        'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => [
            ['id' => $okMessage['id'], 'threadId' => $okMessage['threadId']],
            ['id' => $limitedMessage['id'], 'threadId' => $limitedMessage['threadId']],
        ]]),
    ]);

    runSync($inbox);

    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $inbox->id)->count())->toBe(0);
    expect($inbox->refresh()->gmail_credentials)->toHaveKey('rate_limited_until');
});

test('a 429 on a later backfill page keeps the tickets from earlier pages', function () {
    $inbox = createGmailInbox();
    $firstPageMessage = fakeGmailMessage();
    $secondPageMessage = fakeGmailMessage();
    Http::fake([
        'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['historyId' => '800001']),
        'gmail.googleapis.com/gmail/v1/users/me/messages?*pageToken=page-2*' => Http::response(['messages' => [
            ['id' => $secondPageMessage['id'], 'threadId' => $secondPageMessage['threadId']],
        ]]),
        'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response([
            'messages' => [['id' => $firstPageMessage['id'], 'threadId' => $firstPageMessage['threadId']]],
            'nextPageToken' => 'page-2',
        ]),
        "gmail.googleapis.com/gmail/v1/users/me/messages/{$firstPageMessage['id']}?*" => Http::response($firstPageMessage),
        "gmail.googleapis.com/gmail/v1/users/me/messages/{$secondPageMessage['id']}?*" => Http::response(['error' => ['code' => 429]], 429),
    ]);

    runSync($inbox);

    expect(Ticket::withoutGlobalScopes()->where('gmail_thread_id', $firstPageMessage['threadId'])->exists())->toBeTrue();
    expect($inbox->refresh()->gmail_credentials)->toHaveKey('rate_limited_until');
    expect($inbox->gmail_credentials)->not->toHaveKey('history_id');
});

test('a 429 while processing a message is not treated as a failed message', function () {
    $inbox = createGmailInbox();
    $message = fakeGmailMessage();

    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('fetchMessages')->andReturn(['messages' => [$message], 'historyId' => '700001']);
    $gmailService->shouldReceive('extractMessageBody')->andThrow(new GmailRateLimitedException(now()->addMinutes(15)));

    (new SyncGmailInboxJob($inbox->id))->handle($gmailService, app(EmailBlockPatternService::class), app(SlaService::class));

    expect($inbox->refresh()->gmail_credentials)->toHaveKey('rate_limited_until');
});

test('a rate limited inbox does not stop other inboxes from syncing', function () {
    $limitedInbox = createGmailInbox();
    $limitedInbox->update(['gmail_credentials' => [...$limitedInbox->gmail_credentials, 'rate_limited_until' => now()->addMinutes(10)->toIso8601String()]]);
    $otherInbox = createGmailInbox();
    Http::fake(fakeGmailApiResponses([fakeGmailMessage()]));

    (new SyncGmailInboxJob)->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $otherInbox->id)->count())->toBe(1);
    expect(Ticket::withoutGlobalScopes()->where('inbox_id', $limitedInbox->id)->count())->toBe(0);
});

// --- Backfill throttling ---

test('backfill does not refetch a message that is already imported', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();
    TicketMessage::factory()->create(['gmail_message_id' => $msg['id'], 'body' => '<p>Al geimporteerd</p>']);
    Http::fake(fakeGmailApiResponses([$msg]));

    runSync($inbox);

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), "/messages/{$msg['id']}"));
});

test('backfill still refetches an imported message whose body has cid references', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();
    TicketMessage::factory()->create(['gmail_message_id' => $msg['id'], 'body' => '<img src="cid:image001@domain">']);
    Http::fake(fakeGmailApiResponses([$msg]));

    runSync($inbox);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), "/messages/{$msg['id']}"));
});

// --- failed() Safety Net ---

test('failed() method emits Log::critical with inbox context', function () {
    $logSpy = Mockery::spy('log');
    $logSpy->shouldReceive('channel')->with('gmail')->andReturnSelf();
    Log::swap($logSpy);

    $job = new SyncGmailInboxJob('test-inbox-id');
    $job->failed(new RuntimeException('Queue timeout'));

    $logSpy->shouldHaveReceived('critical')
        ->once()
        ->withArgs(function (string $message, array $context) {
            return $message === 'SyncGmailInboxJob permanently failed'
                && $context['inbox_id'] === 'test-inbox-id'
                && $context['error'] === 'Queue timeout';
        });
});

// --- Logging Readability ---

test('per-message error log includes subject and sender', function () {
    $logSpy = Mockery::spy('log');
    $logSpy->shouldReceive('channel')->with('gmail')->andReturnSelf();
    Log::swap($logSpy);

    $org = Organization::factory()->create();
    $inbox = createGmailInbox($org);

    $failingMsg = fakeGmailMessage([
        'id' => 'log-test-msg',
        'threadId' => 'log-test-thread',
        'internalDate' => (string) now()->subHour()->getTimestampMs(),
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'klant@example.com'],
                ['name' => 'Subject', 'value' => 'Mijn belangrijke vraag'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Content</p>')],
        ],
    ]);

    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('fetchMessages')->andReturn(['messages' => [$failingMsg], 'historyId' => '12345']);
    $gmailService->shouldReceive('extractMessageBody')->andThrow(new RuntimeException('API error'));

    (new SyncGmailInboxJob($inbox->id))->handle($gmailService, app(EmailBlockPatternService::class), app(SlaService::class));

    $logSpy->shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) use ($inbox) {
            return $message === 'Gmail bericht verwerking mislukt'
                && $context['message_id'] === 'log-test-msg'
                && $context['inbox_id'] === $inbox->id
                && $context['subject'] === 'Mijn belangrijke vraag'
                && $context['from'] === 'klant@example.com'
                && $context['error'] === 'API error';
        });
});

test('inbox-level error log does not include stack trace', function () {
    $logSpy = Mockery::spy('log');
    $logSpy->shouldReceive('channel')->with('gmail')->andReturnSelf();
    Log::swap($logSpy);

    $org = Organization::factory()->create();
    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $org->id,
        'gmail_credentials' => [
            'access_token' => 'bad-token',
            'refresh_token' => 'bad-refresh',
            'expires_at' => now()->subHour()->getTimestampMs(),
        ],
    ]);

    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $logSpy->shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) use ($inbox) {
            return str_contains($message, $inbox->id)
                && isset($context['exception'])
                && isset($context['error'])
                && ! isset($context['trace']);
        });
});

// --- Incremental historyId Sync ---

test('uses incremental sync when history_id exists in credentials', function () {
    $inbox = createGmailInboxWithHistoryId();

    $msg = fakeGmailMessage(['id' => 'incremental-msg-1', 'threadId' => 'thread-inc-1']);

    Http::fake(array_merge(
        fakeGmailHistoryApiResponse(['incremental-msg-1'], '100001'),
        ['gmail.googleapis.com/gmail/v1/users/me/messages/incremental-msg-1?*' => Http::response($msg)],
    ));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);

    // Should NOT have called messages.list (full backfill)
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/messages?'));
});

test('falls back to full backfill when history_id returns 404', function () {
    $inbox = createGmailInboxWithHistoryId();

    $msg = fakeGmailMessage(['id' => 'fallback-msg-1', 'threadId' => 'thread-fb-1']);

    Http::fake(array_merge(
        ['gmail.googleapis.com/gmail/v1/users/me/history?*' => Http::response(['error' => 'notFound'], 404)],
        fakeGmailApiResponses([$msg], '200001'),
    ));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

test('falls back to full backfill when history_id returns 410', function () {
    $inbox = createGmailInboxWithHistoryId();

    $msg = fakeGmailMessage(['id' => 'fallback-msg-2', 'threadId' => 'thread-fb-2']);

    Http::fake(array_merge(
        ['gmail.googleapis.com/gmail/v1/users/me/history?*' => Http::response(['error' => 'gone'], 410)],
        fakeGmailApiResponses([$msg], '200002'),
    ));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);
});

test('does full backfill when no history_id in credentials', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage(['id' => 'full-backfill-msg', 'threadId' => 'thread-full-1']);

    Http::fake(fakeGmailApiResponses([$msg], '300001'));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(1);

    // Should NOT have called history API
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/history?'));
});

test('persists history_id in credentials after clean run', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage();

    Http::fake(fakeGmailApiResponses([$msg], '500001'));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $inbox->refresh();
    $credentials = $inbox->gmail_credentials;
    expect($credentials['history_id'])->toBe('500001');
});

test('updates history_id after successful incremental sync', function () {
    $inbox = createGmailInboxWithHistoryId(historyId: '80000');

    $msg = fakeGmailMessage(['id' => 'inc-update-msg', 'threadId' => 'thread-inc-update']);

    Http::fake(array_merge(
        fakeGmailHistoryApiResponse(['inc-update-msg'], '80001'),
        ['gmail.googleapis.com/gmail/v1/users/me/messages/inc-update-msg?*' => Http::response($msg)],
    ));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $inbox->refresh();
    expect($inbox->gmail_credentials['history_id'])->toBe('80001');
});

// --- RFC Message-ID Extraction ---

test('stores rfc_message_id from Gmail Message-ID header', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage([
        'id' => 'msg-with-rfc-id',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'Jan de Vries <jan@example.com>'],
                ['name' => 'Subject', 'value' => 'Test onderwerp'],
                ['name' => 'Message-ID', 'value' => '<CADVnQy789@mail.gmail.com>'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Hello world</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticketMessage = TicketMessage::where('gmail_message_id', 'msg-with-rfc-id')->first();
    expect($ticketMessage->rfc_message_id)->toBe('<CADVnQy789@mail.gmail.com>');
});

test('sets rfc_message_id to null when no Message-ID header in Gmail payload', function () {
    $inbox = createGmailInbox();
    $msg = fakeGmailMessage([
        'id' => 'msg-without-rfc-id',
        'payload' => [
            'headers' => [
                ['name' => 'From', 'value' => 'Jan de Vries <jan@example.com>'],
                ['name' => 'Subject', 'value' => 'Test onderwerp'],
            ],
            'mimeType' => 'text/html',
            'body' => ['data' => base64_encode('<p>Hello world</p>')],
        ],
    ]);

    Http::fake(fakeGmailApiResponses([$msg]));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $ticketMessage = TicketMessage::where('gmail_message_id', 'msg-without-rfc-id')->first();
    expect($ticketMessage->rfc_message_id)->toBeNull();
});

test('incremental sync with no new messages still updates history_id', function () {
    $inbox = createGmailInboxWithHistoryId(historyId: '70000');

    Http::fake(fakeGmailHistoryApiResponse([], '70001'));

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    $inbox->refresh();
    expect($inbox->gmail_credentials['history_id'])->toBe('70001');
    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

// --- Connection resets from the Gmail API ---

test('backfill retries a message after a connection reset', function () {
    Sleep::fake();
    $inbox = createGmailInbox();
    $flaky = fakeGmailMessage(['id' => 'flaky-msg', 'threadId' => 'thread-flaky']);
    $stable = fakeGmailMessage(['id' => 'stable-msg', 'threadId' => 'thread-stable']);

    Http::fake([
        ...fakeGmailApiResponses([$flaky, $stable], '800001'),
        'gmail.googleapis.com/gmail/v1/users/me/messages/flaky-msg?*' => Http::sequence()
            ->pushFailedConnection('cURL error 35: Recv failure: Connection reset by peer')
            ->push($flaky),
    ]);

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(Ticket::withoutGlobalScopes()->count())->toBe(2);
    expect($inbox->refresh()->gmail_credentials['history_id'])->toBe('800001');
});

test('backfill keeps syncing other messages when one keeps failing to connect', function () {
    Sleep::fake();
    $inbox = createGmailInbox();
    $broken = fakeGmailMessage(['id' => 'broken-msg', 'threadId' => 'thread-broken']);
    $stable = fakeGmailMessage(['id' => 'stable-msg', 'threadId' => 'thread-stable']);

    Http::fake([
        ...fakeGmailApiResponses([$broken, $stable], '800002'),
        'gmail.googleapis.com/gmail/v1/users/me/messages/broken-msg?*' => Http::failedConnection('Connection reset by peer'),
    ]);

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(TicketMessage::where('gmail_message_id', 'stable-msg')->exists())->toBeTrue();
    expect(TicketMessage::where('gmail_message_id', 'broken-msg')->exists())->toBeFalse();
});

test('incremental sync keeps syncing other messages when one keeps failing to connect', function () {
    Sleep::fake();
    $inbox = createGmailInboxWithHistoryId(historyId: '90000');
    $stable = fakeGmailMessage(['id' => 'stable-msg', 'threadId' => 'thread-stable']);

    Http::fake([
        'gmail.googleapis.com/gmail/v1/users/me/messages/broken-msg?*' => Http::failedConnection('Connection reset by peer'),
        'gmail.googleapis.com/gmail/v1/users/me/messages/stable-msg?*' => Http::response($stable),
        ...fakeGmailHistoryApiResponse(['broken-msg', 'stable-msg'], '90001'),
    ]);

    (new SyncGmailInboxJob($inbox->id))->handle(app(GmailService::class), app(EmailBlockPatternService::class), app(SlaService::class));

    expect(TicketMessage::where('gmail_message_id', 'stable-msg')->exists())->toBeTrue();
});
