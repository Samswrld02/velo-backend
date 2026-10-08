<?php

namespace App\Notifications;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MentionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(
        public readonly Ticket $ticket,
        public readonly User $mentionedBy,
        public readonly TicketNotepadEntry|TicketMessage $source,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("You were mentioned in ticket #{$this->ticket->ticket_number}")
            ->line("{$this->mentionedBy->name} mentioned you in a note on ticket #{$this->ticket->ticket_number}:")
            ->line("\"{$this->source->plainTextPreview()}\"")
            ->line("Subject of the ticket: {$this->ticket->subject}")
            ->action('Go to the note', $this->source->frontendUrl());
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'mentioned_by' => $this->mentionedBy->id,
            'link_path' => $this->source->frontendPath(),
        ];
    }
}
