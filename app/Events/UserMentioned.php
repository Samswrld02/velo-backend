<?php

namespace App\Events;

use App\Models\Ticket;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserMentioned implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public User $mentionedUser,
        public User $mentionedBy,
        public Ticket $ticket,
        public TicketNotepadEntry $entry,
    ) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->mentionedUser->id}")];
    }

    public function broadcastAs(): string
    {
        return 'MentionedInNote';
    }

    /**
     * @return array{ticket_id: string, ticket_number: int|null, subject: string|null, mentioned_by: string, entry_id: string, preview: string, link_path: string}
     */
    public function broadcastWith(): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'subject' => $this->ticket->subject,
            'mentioned_by' => $this->mentionedBy->name,
            'entry_id' => $this->entry->id,
            'preview' => $this->entry->plainTextPreview(),
            'link_path' => $this->entry->frontendPath(),
        ];
    }
}
