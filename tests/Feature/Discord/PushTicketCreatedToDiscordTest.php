<?php

use App\Enums\AppRole;
use App\Events\TicketUpdated;
use App\Listeners\PushTicketCreatedToDiscord;
use App\Models\Contact;
use App\Models\DiscordGuild;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    config(['app.frontend_url' => 'http://frontend.test']);

    $this->user = User::factory()->create(['name' => 'Sam']);
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->discordRedis = Mockery::mock();
    Redis::shouldReceive('connection')->with('discord')->andReturn($this->discordRedis);

    $this->pushes = new ArrayObject;
});

function createTicketViaApi(): string
{
    return test()->actingAs(test()->user)
        ->postJson('/api/v1/tickets', [
            'inbox_id' => test()->inbox->id,
            'requester_id' => test()->contact->id,
            'subject' => 'Printer werkt niet',
            'priority' => 'high',
        ], ['X-Organization-Id' => test()->org->id])
        ->assertCreated()
        ->json('id');
}

function capturePushes(int $times): void
{
    test()->discordRedis->shouldReceive('rpush')
        ->times($times)
        ->andReturnUsing(function (string $list, string $json) {
            test()->pushes->append(['list' => $list, 'payload' => json_decode($json, true)]);

            return count(test()->pushes);
        });
}

test('the listener is registered for the TicketUpdated event', function () {
    Event::fake();

    Event::assertListening(TicketUpdated::class, PushTicketCreatedToDiscord::class);
});

test('the listener is queued', function () {
    expect(new PushTicketCreatedToDiscord)->toBeInstanceOf(ShouldQueue::class);
});

test('it only queues for created tickets', function (string $action, bool $shouldQueue) {
    $event = new TicketUpdated((string) Str::uuid(), $this->org->id, $action);

    expect((new PushTicketCreatedToDiscord)->shouldQueue($event))->toBe($shouldQueue);
})->with([
    'created' => ['created', true],
    'updated' => ['updated', false],
    'deleted' => ['deleted', false],
    'restored' => ['restored', false],
]);

test('creating a ticket pushes the payload to the linked guild channel', function () {
    DiscordGuild::factory()->for($this->org)->create(['channel_id' => '111111111111111111']);
    capturePushes(1);

    $ticketId = createTicketViaApi();
    $ticket = Ticket::withoutGlobalScopes()->find($ticketId);

    expect($this->pushes[0]['list'])->toBe('discord:events')
        ->and($this->pushes[0]['payload'])->toMatchArray([
            'type' => 'ticket.created',
            'channel_id' => '111111111111111111',
            'ticket_id' => $ticketId,
            'ticket_number' => (string) $ticket->ticket_number, // the Go bot reads it as a string
            'subject' => 'Printer werkt niet',
            'priority' => 'high',
            'channel_type' => 'portal',
            'inbox' => $this->inbox->name,
            'requester' => $this->contact->name,
            'created_by' => 'Sam',
            'url' => 'http://frontend.test/tickets/'.$ticketId,
        ])
        ->and($this->pushes[0]['payload']['occurred_at'])->toBeString();
});

test('it pushes one message per linked guild', function () {
    $guilds = DiscordGuild::factory()->count(2)->for($this->org)->create();
    capturePushes(2);

    createTicketViaApi();

    expect(collect($this->pushes)->pluck('payload.channel_id')->all())
        ->toEqualCanonicalizing($guilds->pluck('channel_id')->all());
});

test('it pushes nothing without a linked guild', function () {
    $this->discordRedis->shouldNotReceive('rpush');

    createTicketViaApi();
});

test('it ignores guilds of other organizations', function () {
    DiscordGuild::factory()->create();
    $this->discordRedis->shouldNotReceive('rpush');

    createTicketViaApi();
});

test('a ticket without creator sends created_by as null', function () {
    DiscordGuild::factory()->for($this->org)->create();
    capturePushes(1);

    $ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'created_by' => null,
    ]);

    (new PushTicketCreatedToDiscord)->handle(new TicketUpdated($ticket->id, $this->org->id, 'created'));

    expect($this->pushes[0]['payload'])->toHaveKey('created_by', null);
});

test('it pushes nothing when the ticket no longer exists', function () {
    DiscordGuild::factory()->for($this->org)->create();
    $this->discordRedis->shouldNotReceive('rpush');

    (new PushTicketCreatedToDiscord)->handle(new TicketUpdated((string) Str::uuid(), $this->org->id, 'created'));
});
