<?php

namespace App\Events;

use App\Models\Ticket;
use App\Models\TicketMessage;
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
        public TicketNotepadEntry|TicketMessage $source,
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
     * @return array{ticket_id: string, ticket_number: int|null, subject: string|null, mentioned_by: string, entry_id: string|null, message_id: string|null, preview: string, link_path: string}
     */
    public function broadcastWith(): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'subject' => $this->ticket->subject,
            'mentioned_by' => $this->mentionedBy->name,
            'entry_id' => $this->source instanceof TicketNotepadEntry ? $this->source->id : null,
            'message_id' => $this->source instanceof TicketMessage ? $this->source->id : null,
            'preview' => $this->source->plainTextPreview(),
            'link_path' => $this->source->frontendPath(),
        ];
    }
}
