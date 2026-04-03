<?php

namespace App\Observers;

use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

class TicketNumberObserver
{
    public function creating(Ticket $ticket): void
    {
        DB::transaction(function () use ($ticket): void {
            $seq = DB::table('ticket_number_sequences')
                ->where('organization_id', $ticket->organization_id)
                ->lockForUpdate()
                ->first();

            $ticket->ticket_number = $seq->next_val;

            DB::table('ticket_number_sequences')
                ->where('organization_id', $ticket->organization_id)
                ->update(['next_val' => $seq->next_val + 1]);
        });
    }
}
