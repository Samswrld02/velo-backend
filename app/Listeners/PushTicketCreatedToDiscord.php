<?php

namespace App\Listeners;

use App\Events\TicketUpdated;
use App\Models\DiscordGuild;
use App\Models\Ticket;
use App\Services\DiscordService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Redis;

/**
 * Tells the Discord bot about a new ticket, once per linked guild, so it posts in that guild's linked channel.
 */
class PushTicketCreatedToDiscord implements ShouldQueue
{
    /**
     * TicketUpdated fires on every change; only a new ticket is worth a job.
     */
    public function shouldQueue(TicketUpdated $event): bool
    {
        return $event->action === 'created';
    }

    public function handle(TicketUpdated $event): void
    {
        // No current organization inside a queued job, so skip the organization scope
        $ticket = Ticket::withoutGlobalScopes()
            ->with(['inbox', 'requester', 'createdBy'])
            ->find($event->ticketId);

        if ($ticket === null) {
            return;
        }

        $guilds = DiscordGuild::query()->where('organization_id', $event->organizationId)->get();

        foreach ($guilds as $guild) {
            Redis::connection('discord')->rpush(DiscordService::BOT_EVENTS_LIST, json_encode([
                'type' => 'ticket.created',
                'channel_id' => $guild->channel_id,
                'ticket_id' => $ticket->id,
                'ticket_number' => "{$ticket->ticket_number}",
                'subject' => $ticket->subject,
                'priority' => $ticket->priority->value,
                'channel_type' => $ticket->channel->value,
                'inbox' => $ticket->inbox->name,
                'requester' => $ticket->requester->name,
                'created_by' => $ticket->createdBy?->name,
                'url' => config('app.frontend_url').'/tickets/'.$ticket->id,
                'occurred_at' => now()->toIso8601String(),
            ]));
        }
    }
}
