<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SyncGmailInboxJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly ?string $inboxId = null,
    ) {}

    public function handle(): void
    {
        // BE-15: Full Gmail sync implementation.
        // When inboxId is null, syncs all active Gmail inboxes.
        // When inboxId is set, syncs only the specified inbox.
    }
}
