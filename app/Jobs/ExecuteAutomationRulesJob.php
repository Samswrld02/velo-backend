<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ExecuteAutomationRulesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly string $inboxId,
        public readonly string $eventType,
        public readonly string $ticketId,
    ) {}

    public function handle(): void
    {
        // BE-23: Full automation rule evaluation and action dispatch.
    }
}
