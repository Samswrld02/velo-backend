<?php

use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\HtmlSanitizerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

test('null body guard is defensive — schema enforces NOT NULL', function () {
    // The body column is NOT NULL in the migration. Attempting a null insert
    // via DB::table() (bypassing Eloquent) should fail, proving the guard
    // in the command is defensive-only for potential legacy/corrupted data.
    try {
        DB::table('ticket_messages')->insert([
            'id' => (string) Str::uuid(),
            'ticket_id' => $this->ticket->id,
            'author_type' => 'agent',
            'author_id' => (string) Str::uuid(),
            'visibility' => 'public',
            'body' => null,
            'gmail_message_id' => null,
            'created_at' => now(),
        ]);
    } catch (Throwable) {
        // NOT NULL constraint correctly prevents null body — guard is defensive-only
        expect(true)->toBeTrue();

        return;
    }

    // If the DB allowed null (shouldn't happen), verify the command handles it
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

    $sanitizer = Mockery::mock(HtmlSanitizerService::class);
    $sanitizer->shouldReceive('sanitize')
        ->andThrow(new RuntimeException('Purification failed'));
    $this->app->instance(HtmlSanitizerService::class, $sanitizer);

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
