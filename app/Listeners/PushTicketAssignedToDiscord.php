<?php

namespace App\Listeners;

use App\Events\TicketAssigned;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Redis;

class PushTicketAssignedToDiscord implements ShouldQueue
{
    public const REDIS_LIST = 'discord:ticket_assigned';

    public function handle(TicketAssigned $event): void
    {
        $assignee = $event->assignee;

        if ($assignee->user_id === $event->assignedBy->id) {
            return;
        }

        $discordAccount = $assignee->user->discordAccount;

        if ($discordAccount === null) {
            return;
        }

        Redis::connection('discord')->rpush(self::REDIS_LIST, json_encode([
            'type' => 'ticket.assigned',
            'discord_user_id' => $discordAccount->provider_user_id,
            'ticket_id' => $assignee->ticket->id,
            'ticket_number' => "{$assignee->ticket->ticket_number}",
            'subject' => $assignee->ticket->subject,
            'assigned_by' => $event->assignedBy->name,
            'url' => config('app.frontend_url').'/tickets/'.$assignee->ticket->id,
            'occurred_at' => now()->toIso8601String(),
        ]));
    }
}
