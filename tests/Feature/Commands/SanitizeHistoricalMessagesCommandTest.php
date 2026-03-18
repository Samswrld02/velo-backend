<?php

use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
});

test('it sanitizes API-created messages with unsafe HTML', function () {
    $message = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Hello</p><script>alert("xss")</script><div onclick="evil()">text</div>',
        'gmail_message_id' => null,
    ]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->assertSuccessful();

    $message->refresh();
    expect($message->body)->not->toContain('<script>')
        ->and($message->body)->not->toContain('onclick')
        ->and($message->body)->toContain('<p>Hello</p>');
});

test('it skips messages where gmail_message_id is set', function () {
    $apiMessage = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Clean</p><script>alert("xss")</script>',
        'gmail_message_id' => null,
    ]);

    $externalMessage = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Has inline image</p><img src="data:image/png;base64,abc123">',
        'gmail_message_id' => 'gmail-123',
    ]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->assertSuccessful();

    $apiMessage->refresh();
    $externalMessage->refresh();

    expect($apiMessage->body)->not->toContain('<script>');
    expect($externalMessage->body)->toContain('data:image/png;base64,abc123');
});

test('it does not modify already-clean messages', function () {
    $message = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Already clean HTML</p>',
        'gmail_message_id' => null,
    ]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->expectsOutputToContain('Changed   : 0')
        ->assertSuccessful();

    $message->refresh();
    expect($message->body)->toBe('<p>Already clean HTML</p>');
});

test('it is idempotent', function () {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Hello</p><script>alert("xss")</script>',
        'gmail_message_id' => null,
    ]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->assertSuccessful();

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->expectsOutputToContain('Changed   : 0')
        ->assertSuccessful();
});

test('dry-run reports changes without saving', function () {
    $message = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Hello</p><script>alert("xss")</script>',
        'gmail_message_id' => null,
    ]);

    $this->artisan('messages:sanitize-html', ['--dry-run' => true])
        ->expectsOutputToContain('Changed   : 1')
        ->assertSuccessful();

    $message->refresh();
    expect($message->body)->toContain('<script>');
});

test('it handles empty body gracefully', function () {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '',
        'gmail_message_id' => null,
    ]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->expectsOutputToContain('Errors    : 0')
        ->assertSuccessful();
});

test('it respects chunk option', function () {
    for ($i = 0; $i < 5; $i++) {
        TicketMessage::factory()->create([
            'ticket_id' => $this->ticket->id,
            'body' => '<p>Message '.$i.'</p><script>xss</script>',
            'gmail_message_id' => null,
        ]);
    }

    $this->artisan('messages:sanitize-html', ['--force' => true, '--chunk' => 2])
        ->expectsOutputToContain('Changed   : 5')
        ->assertSuccessful();
});

test('it reports zero messages when none exist', function () {
    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->expectsOutputToContain('No messages to process.')
        ->assertSuccessful();
});

test('it handles null body gracefully', function () {
    // The body column is NOT NULL in the migration, but MySQL in certain modes
    // or legacy data could have null values. Temporarily allow null to test the guard.
    DB::statement('CREATE TABLE ticket_messages_backup AS SELECT * FROM ticket_messages');
    DB::statement('DROP TABLE ticket_messages');
    DB::statement('CREATE TABLE ticket_messages (
        id VARCHAR(36) PRIMARY KEY,
        ticket_id VARCHAR(36),
        author_type VARCHAR(255),
        author_id VARCHAR(36),
        visibility VARCHAR(255),
        body LONGTEXT,
        via VARCHAR(255),
        gmail_message_id VARCHAR(255),
        in_reply_to_message_id VARCHAR(36),
        created_at TIMESTAMP
    )');

    $message = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => 'placeholder',
        'gmail_message_id' => null,
    ]);

    DB::table('ticket_messages')->where('id', $message->id)->update(['body' => null]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->expectsOutputToContain('Errors    : 0')
        ->assertSuccessful();
});

test('it exits with failure when errors occur', function () {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Normal message</p>',
        'gmail_message_id' => null,
    ]);

    $sanitizer = Mockery::mock(\App\Services\HtmlSanitizerService::class);
    $sanitizer->shouldReceive('sanitize')
        ->andThrow(new \RuntimeException('Purification failed'));
    $this->app->instance(\App\Services\HtmlSanitizerService::class, $sanitizer);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->expectsOutputToContain('Errors    : 1')
        ->assertFailed();
});

test('it strips data: URIs from API-created messages', function () {
    $message = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'body' => '<p>Click <a href="data:text/html,<script>alert(1)</script>">here</a></p>',
        'gmail_message_id' => null,
    ]);

    $this->artisan('messages:sanitize-html', ['--force' => true])
        ->assertSuccessful();

    $message->refresh();
    expect($message->body)->not->toContain('data:text/html');
});
