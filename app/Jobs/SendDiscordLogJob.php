<?php

namespace App\Jobs;

use App\Models\Inbox;
use App\Models\Ticket;
use App\Services\DiscordService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class SendDiscordLogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $inboxId,
        public readonly string $ticketId,
        public readonly string $eventType,
        public readonly array $details = [],
    ) {}

    public function handle(DiscordService $discordService): void
    {
        $inbox = Inbox::withoutGlobalScopes()
            ->with('organization')
            ->find($this->inboxId);

        if (! $inbox?->organization) {
            return;
        }

        $ticket = Ticket::withoutGlobalScopes()
            ->with('requester')
            ->find($this->ticketId);

        if (! $ticket) {
            return;
        }

        $organization = $inbox->organization;

        if ($this->eventType === 'ticket_created' && $inbox->discord_webhook_url) {
            $discordService->sendNewTicketNotification($inbox, $ticket, $organization);
        }

        if ($inbox->discord_log_webhook_url) {
            $actorName = $this->details['actorName'] ?? '';
            $discordService->sendActivityLog(
                $inbox,
                $ticket,
                $organization,
                $this->eventType,
                $actorName,
                $this->details,
            );
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('SendDiscordLogJob failed', [
            'inbox_id' => $this->inboxId,
            'ticket_id' => $this->ticketId,
            'event_type' => $this->eventType,
            'exception' => $exception->getMessage(),
        ]);
    }
}
