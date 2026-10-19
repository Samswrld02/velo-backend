<?php

use App\Enums\AppRole;
use App\Events\TicketAssigned;
use App\Listeners\PushTicketAssignedToDiscord;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserProvider;
use App\Models\UserRole;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;

beforeEach(function () {
    Notification::fake();
    config(['app.frontend_url' => 'http://frontend.test']);

    $this->user = User::factory()->create(['name' => 'Sam']);
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'subject' => 'Printer werkt niet',
    ]);

    $this->assignableUser = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->assignableUser->id]);

    $this->discordRedis = Mockery::mock();
    Redis::shouldReceive('connection')->with('discord')->andReturn($this->discordRedis);
});

function assignTicket(User $assignee): void
{
    test()->actingAs(test()->user)
        ->postJson('/api/v1/tickets/'.test()->ticket->id.'/assignees', [
            'user_id' => $assignee->id,
        ], ['X-Organization-Id' => test()->org->id])
        ->assertCreated();
}

test('the listener is registered for the TicketAssigned event', function () {
    Event::fake();

    Event::assertListening(TicketAssigned::class, PushTicketAssignedToDiscord::class);
});

test('the listener is queued', function () {
    expect(new PushTicketAssignedToDiscord)->toBeInstanceOf(ShouldQueue::class);
});

test('assigning a user with a linked discord account pushes the payload to redis', function () {
    UserProvider::factory()->discord()->for($this->assignableUser)->create([
        'provider_user_id' => '123456789012345678',
    ]);

    $this->discordRedis->shouldReceive('rpush')
        ->once()
        ->withArgs(function (string $list, string $json) {
            $payload = json_decode($json, true);

            return $list === 'discord:ticket_assigned'
                && $payload['type'] === 'ticket.assigned'
                && $payload['discord_user_id'] === '123456789012345678'
                && $payload['ticket_id'] === $this->ticket->id
                && $payload['ticket_number'] === (string) $this->ticket->ticket_number // the Go bot reads it as a string
                && $payload['subject'] === 'Printer werkt niet'
                && $payload['assigned_by'] === 'Sam'
                && $payload['url'] === 'http://frontend.test/tickets/'.$this->ticket->id
                && is_string($payload['occurred_at']);
        });

    assignTicket($this->assignableUser);
});

test('assigning a user without a linked discord account pushes nothing', function () {
    $this->discordRedis->shouldNotReceive('rpush');

    assignTicket($this->assignableUser);
});

test('assigning yourself pushes nothing', function () {
    UserProvider::factory()->discord()->for($this->user)->create();

    $this->discordRedis->shouldNotReceive('rpush');

    assignTicket($this->user);
});

test('the discord redis connection has no key prefix so the bot reads the exact list name', function () {
    expect(config('database.redis.discord.options.prefix'))->toBe('');
});
