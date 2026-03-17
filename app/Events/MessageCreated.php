<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class MessageCreated implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(
        public readonly string $messageId,
        public readonly string $ticketId,
        public readonly string $organizationId,
    ) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("ticket.{$this->ticketId}")];
    }

    public function broadcastAs(): string
    {
        return 'MessageCreated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->messageId,
            'ticket_id' => $this->ticketId,
        ];
    }
}
