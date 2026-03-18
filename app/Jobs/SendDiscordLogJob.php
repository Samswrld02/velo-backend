<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendDiscordLogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $inboxId,
        public readonly string $ticketId,
        public readonly string $eventType,
        public readonly array $details = [],
    ) {}

    public function handle(): void
    {
        // BE-24: Full Discord webhook embed implementation.
    }
}
