<?php

namespace App\Listeners;

use App\Events\UserMentioned;
use App\Events\UsersMentioned;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketNotepadEntry;
use App\Notifications\MentionNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class SendMentionNotifications implements ShouldQueue
{
    /**
     * Create an in-app notification, send a mail and broadcast a realtime toast to every newly mentioned user.
     */
    public function handle(UsersMentioned $event): void
    {
        $source = $event->source;
        $ticket = Ticket::withoutGlobalScopes()->findOrFail($source->ticket_id);

        foreach ($event->mentionedUsers as $user) {
            Notification::create([
                'ticket_id' => $ticket->id,
                'ticket_notepad_entry_id' => $source instanceof TicketNotepadEntry ? $source->id : null,
                'ticket_message_id' => $source instanceof TicketMessage ? $source->id : null,
                'user_id' => $user->id,
                'type' => 'ticket_mention',
                'customer_name' => $event->mentionedBy->name,
                'subject' => $ticket->subject,
                'preview' => $source->plainTextPreview(),
                'link_path' => $source->frontendPath(),
                'ticket_number' => $ticket->ticket_number,
            ]);

            $user->notify(new MentionNotification($ticket, $event->mentionedBy, $source));

            UserMentioned::dispatch($user, $event->mentionedBy, $ticket, $source);
        }
    }
}
