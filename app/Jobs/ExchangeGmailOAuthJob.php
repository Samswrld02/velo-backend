<?php

namespace App\Jobs;

use App\Models\Inbox;
use App\Services\GmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ExchangeGmailOAuthJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly string $inboxId,
        public readonly string $code,
        public readonly string $redirectUri,
    ) {}

    public function handle(GmailService $gmailService): void
    {
        $inbox = Inbox::findOrFail($this->inboxId);
        $credentials = $inbox->gmail_credentials ?? [];

        $tokens = $gmailService->exchangeAuthCode($this->code, $this->redirectUri, $credentials);

        $inbox->update([
            'gmail_credentials' => array_merge($credentials, [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? $credentials['refresh_token'] ?? null,
                'expires_at' => now()->getTimestampMs() + ($tokens['expires_in'] * 1000),
                'connected' => true,
            ]),
        ]);
    }
}
