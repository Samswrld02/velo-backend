<?php

use App\Jobs\SendDiscordLogJob;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use App\Services\DiscordService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    Http::fake(['*' => Http::response([], 204)]);

    $this->organization = Organization::factory()->create([
        'brand_colors' => ['primary' => '#4acd81', 'secondary' => '#1A1F2C'],
    ]);

    $this->inbox = Inbox::factory()->for($this->organization)->create([
        'discord_webhook_url' => 'https://discord.com/api/webhooks/main/token',
        'discord_log_webhook_url' => 'https://discord.com/api/webhooks/log/token',
    ]);

    $this->contact = Contact::factory()->for($this->organization)->create([
        'name' => 'Jan de Vries',
    ]);

    $this->ticket = Ticket::factory()->for($this->organization)->create([
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'subject' => 'Hulp nodig met bestelling',
    ]);
});

it('sends both main and log channel webhooks for ticket_created', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(2);
});

it('sends only log channel webhook for non-creation events', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'status_changed',
        ['oldStatus' => 'new', 'newStatus' => 'in_progress', 'actorName' => 'Admin'],
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(1);
});

it('sends only main channel when only discord_webhook_url is set', function (): void {
    $this->inbox->update(['discord_log_webhook_url' => null]);

    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(1);
});

it('sends only log channel when only discord_log_webhook_url is set', function (): void {
    $this->inbox->update(['discord_webhook_url' => null]);

    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(1);
});

it('sends no webhooks when neither URL is set', function (): void {
    $this->inbox->update([
        'discord_webhook_url' => null,
        'discord_log_webhook_url' => null,
    ]);

    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(0);
});

it('completes silently when inbox does not exist', function (): void {
    (new SendDiscordLogJob(
        'non-existent-uuid',
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(0);
});

it('completes silently when ticket does not exist', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        'non-existent-uuid',
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(0);
});

it('completes without exception when webhook returns error', function (): void {
    Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);

    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSentCount(2);
});

it('sends new ticket embed with correct structure', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'main')) {
            return true;
        }

        $data = $request->data();

        return isset($data['embeds'][0])
            && $data['embeds'][0]['title'] === '🎫 Nieuw support bericht'
            && str_contains($data['embeds'][0]['description'], $this->ticket->subject)
            && $data['embeds'][0]['fields'][0]['value'] === 'Jan de Vries'
            && isset($data['components'][0]['components'][0]['label'])
            && $data['components'][0]['components'][0]['label'] === 'Open Ticket';
    });
});

it('sends critical priority embed with red color and mention', function (): void {
    $this->organization->update(['discord_critical_role_id' => '123456789']);

    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'priority_changed',
        ['oldPriority' => 'normal', 'newPriority' => 'critical', 'actorName' => 'Admin'],
    ))->handle(app(DiscordService::class));

    Http::assertSent(function ($request) {
        $data = $request->data();

        return isset($data['embeds'][0])
            && $data['embeds'][0]['color'] === 16711680
            && str_contains($data['content'] ?? '', '🚨 **URGENT: Prioriteit naar kritiek!**')
            && str_contains($data['content'] ?? '', '<@&123456789>');
    });
});

it('sends critical tag embed with red color', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'tag_added',
        ['tagName' => 'Kritieke fout', 'actorName' => 'Admin'],
    ))->handle(app(DiscordService::class));

    Http::assertSent(function ($request) {
        $data = $request->data();

        return isset($data['embeds'][0])
            && $data['embeds'][0]['color'] === 16711680
            && str_contains($data['content'] ?? '', '🚨 **URGENT: Kritieke fout gemeld!**');
    });
});

it('sends activity log with correct Dutch event descriptions', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'assignee_added',
        ['assigneeName' => 'Pieter', 'actorName' => 'Admin'],
    ))->handle(app(DiscordService::class));

    Http::assertSent(function ($request) {
        $data = $request->data();

        return isset($data['embeds'][0])
            && str_contains($data['embeds'][0]['description'], 'Medewerker toegevoegd: **Pieter**')
            && $data['embeds'][0]['fields'][0]['value'] === 'Admin';
    });
});

it('sends customer_replied embed with sender name in description', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'customer_replied',
        ['senderName' => 'Jan de Vries'],
    ))->handle(app(DiscordService::class));

    Http::assertSent(function ($request) {
        $data = $request->data();

        return isset($data['embeds'][0])
            && str_contains($data['embeds'][0]['title'], '💬')
            && str_contains($data['embeds'][0]['title'], 'Klant heeft gereageerd')
            && str_contains($data['embeds'][0]['description'], 'Reactie ontvangen van: **Jan de Vries**');
    });
});

it('uses dash as fallback sender name when senderName is missing in customer_replied', function (): void {
    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'customer_replied',
        [],
    ))->handle(app(DiscordService::class));

    Http::assertSent(function ($request) {
        $data = $request->data();

        return isset($data['embeds'][0])
            && str_contains($data['embeds'][0]['description'], 'Reactie ontvangen van: **-**');
    });
});

it('logs warning when webhook returns non-2xx response', function (): void {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);
    Log::spy();

    (new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'ticket_created',
    ))->handle(app(DiscordService::class));

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context) => $message === 'Discord webhook returned non-2xx response'
            && $context['status'] === 429);
});

it('logs error when job fails via failed method', function (): void {
    Log::spy();

    $job = new SendDiscordLogJob(
        $this->inbox->id,
        $this->ticket->id,
        'status_changed',
        ['oldStatus' => 'new', 'newStatus' => 'in_progress'],
    );

    $job->failed(new RuntimeException('Connection timed out'));

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context) => $message === 'SendDiscordLogJob failed'
            && $context['inbox_id'] === $this->inbox->id
            && $context['ticket_id'] === $this->ticket->id
            && $context['event_type'] === 'status_changed'
            && $context['exception'] === 'Connection timed out');
});
