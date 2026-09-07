<?php

namespace App\Observers;

use App\Jobs\SendDiscordLogJob;
use App\Models\ActivityLog;

class ActivityLogObserver
{
    public function created(ActivityLog $log): void
    {
        if (! $log->inbox_id || ! $log->ticket_id) {
            return;
        }

        dispatch(new SendDiscordLogJob(
            $log->inbox_id,
            $log->ticket_id,
            $log->event_type,
            array_merge($log->details ?? [], ['actorName' => $log->actor_name ?? '']),
        ))->afterResponse();
    }
}
