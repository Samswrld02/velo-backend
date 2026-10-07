<?php

namespace App\Listeners;

use App\Events\UserMentionedInNotepad;
use App\Events\UsersMentionedInNotepad;
use App\Models\Notification;
use App\Models\Ticket;
use App\Notifications\NotepadMentionNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class SendNotepadMentionNotifications implements ShouldQueue
{
    /**
     * Create an in-app notification, send a mail and broadcast a realtime toast to every newly mentioned user.
     */
    public function handle(UsersMentionedInNotepad $event): void
    {
        $ticket = Ticket::withoutGlobalScopes()->findOrFail($event->entry->ticket_id);

        foreach ($event->mentionedUsers as $user) {
            Notification::create([
                'ticket_id' => $ticket->id,
                'ticket_notepad_entry_id' => $event->entry->id,
                'user_id' => $user->id,
                'type' => 'ticket_mention',
                'customer_name' => $event->mentionedBy->name,
                'subject' => $ticket->subject,
                'preview' => $event->entry->plainTextPreview(),
                'ticket_number' => $ticket->ticket_number,
            ]);

            $user->notify(new NotepadMentionNotification($ticket, $event->mentionedBy, $event->entry));

            UserMentionedInNotepad::dispatch($user, $event->mentionedBy, $ticket, $event->entry);
        }
    }
}
