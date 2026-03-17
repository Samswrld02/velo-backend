<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendTicketReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly string $messageId,
        public readonly string $organizationId,
    ) {}

    public function handle(): void
    {
        // BE-16: Implement Gmail/Postmark outbound email routing.
        // Will load message → ticket → inbox → contact and send via configured provider.
    }
}
