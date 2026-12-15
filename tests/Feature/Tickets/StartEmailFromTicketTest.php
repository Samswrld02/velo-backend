<?php

use App\Enums\AppRole;
use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Jobs\SendTicketReplyJob;
use App\Jobs\SyncGmailInboxJob;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'email_address' => 'support@test.com',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'connected' => true,
            'history_id' => '100',
        ],
    ]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'email' => 'jan@example.com',
    ]);

    $this->createTicket = fn (array $data = []): TestResponse => $this->actingAs($this->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => $this->inbox->id,
            'requester_id' => $this->contact->id,
            'subject' => 'Nieuwe website',
            ...$data,
        ], ['X-Organization-Id' => $this->org->id]);
});

it('emails the description to the contact when send_email is on', function (): void {
    Queue::fake();

    ($this->createTicket)(['description' => "Hallo Jan,\nprijs < 500", 'send_email' => true])->assertCreated();

    $message = TicketMessage::query()->sole();

    expect($message)
        ->author_type->toBe(MessageAuthorType::Agent)
        ->author_id->toBe($this->user->id)
        ->visibility->toBe(MessageVisibility::Public)
        ->via->toBe('email')
        ->and($message->body)->toContain('Hallo Jan,<br')->toContain('prijs &lt; 500')
        ->and(Ticket::query()->sole()->first_response_at)->not->toBeNull();

    Queue::assertPushed(SendTicketReplyJob::class, fn (SendTicketReplyJob $job): bool => $job->messageId === $message->id
        && $job->organizationId === $this->org->id);
});

it('sends nothing when send_email is off or missing', function (array $data): void {
    Queue::fake();

    ($this->createTicket)(['description' => 'Klant belde', ...$data])->assertCreated();

    expect(TicketMessage::query()->count())->toBe(0)
        ->and(Ticket::query()->sole()->first_response_at)->toBeNull();
    Queue::assertNotPushed(SendTicketReplyJob::class);
})->with([
    'off' => [['send_email' => false]],
    'missing' => [[]],
]);

it('requires a description when send_email is on', function (): void {
    ($this->createTicket)(['description' => '', 'send_email' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['description' => 'Vul een beschrijving in, dit wordt de tekst van de e-mail.']);

    expect(Ticket::query()->count())->toBe(0);
});

it('puts the answer of the customer in the ticket that started the email', function (): void {
    Http::fake([
        '*/messages/send' => Http::response(['id' => 'sent-id', 'threadId' => 'thread-1']),
        '*/messages/sent-id?*' => Http::response(['payload' => ['headers' => [['name' => 'Message-ID', 'value' => '<sent@mail.gmail.com>']]]]),
        '*/history?*' => Http::response([
            'history' => [['messagesAdded' => [['message' => ['id' => 'answer-id']]]]],
            'historyId' => '101',
        ]),
        '*/messages/answer-id?*' => Http::response([
            'id' => 'answer-id',
            'threadId' => 'thread-1',
            'labelIds' => ['INBOX'],
            'internalDate' => (string) now()->getTimestampMs(),
            'payload' => [
                'mimeType' => 'text/html',
                'headers' => [
                    ['name' => 'From', 'value' => 'Jan <jan@example.com>'],
                    ['name' => 'Subject', 'value' => 'Re: Nieuwe website'],
                ],
                'body' => ['data' => base64_encode('<p>Klinkt goed</p>')],
            ],
        ]),
        '*' => Http::response(['ok' => true]),
    ]);

    ($this->createTicket)(['description' => 'Hallo Jan', 'send_email' => true])->assertCreated();
    app()->call([new SyncGmailInboxJob($this->inbox->id), 'handle']);

    expect(Ticket::query()->count())->toBe(1)
        ->and(Ticket::query()->sole()->messages()->pluck('gmail_message_id')->all())->toEqualCanonicalizing(['sent-id', 'answer-id']);
});
