<?php

namespace App\Observers;

use App\Enums\TicketStatus;
use App\Events\TicketOpened;
use App\Models\Ticket;
use Illuminate\Support\Facades\Auth;

class TicketStatusObserver
{
    /**
     * Handle the Ticket "created" event.
     */
    public function created(Ticket $ticket): void
    {
        //
    }

    /**
     * Handle the Ticket "updated" event.
     */
    public function updated(Ticket $ticket): void
    {
        if (! $ticket->wasChanged('status')) {
            return;
        }

        $original = $ticket->getOriginal('status');
        $NewValue = $ticket->status;
        $user = Auth::user();

        $closed = [TicketStatus::Closed, TicketStatus::Resolved];

        if (in_array($original, $closed, true) && ! in_array($NewValue, $closed, true) && $ticket->assignees->isNotEmpty()) {
            // dispatch event
            TicketOpened::dispatch($ticket, $user);
        }
    }

    /**
     * Handle the Ticket "deleted" event.
     */
    public function deleted(Ticket $ticket): void
    {
        //
    }

    /**
     * Handle the Ticket "restored" event.
     */
    public function restored(Ticket $ticket): void
    {
        //
    }

    /**
     * Handle the Ticket "force deleted" event.
     */
    public function forceDeleted(Ticket $ticket): void
    {
        //
    }
}
