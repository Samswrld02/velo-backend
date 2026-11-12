<?php

namespace App\Listeners;

use App\Events\TicketOpened;
use App\Notifications\TicketReopenedNotficication;

class SendTicketReopenedNotification
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(TicketOpened $event): void
    {
        $event->ticket->assignees->map(fn ($user) => $user->notify(new TicketReopenedNotficication($event->userInitiator, $event->ticket)
        ));
    }
}
