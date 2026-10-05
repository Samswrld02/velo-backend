<?php

namespace App\Events;

use App\Models\Organization;
use App\Models\TicketAssignee;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TicketAssigned implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public TicketAssignee $assignee,
        public User $assignedBy,
        public string $organizationId
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->assignee->user_id}")];
    }

    public function broadcastAs(): string
    {
        return 'AssignedTicket';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'ticket_id' => $this->assignee->ticket_id,
            'ticket_number' => $this->assignee->ticket->ticket_number,
            'subject' => $this->assignee->ticket->subject,
        ];
    }
}
