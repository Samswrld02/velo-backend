<?php

namespace App\Services;

use App\Models\Inbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class GmailService
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    private const REFRESH_BUFFER_MS = 300_000; // 5 minutes

    /**
     * Get a valid access token for the given inbox, refreshing if needed.
     *
     * Uses lockForUpdate() to prevent concurrent queue workers from
     * triggering simultaneous token refreshes for the same inbox.
     */
    public function refreshTokenIfNeeded(Inbox $inbox): string
    {
        $credentials = $inbox->gmail_credentials;

        if (! is_array($credentials) || empty($credentials['access_token'])) {
            throw new \RuntimeException('Gmail-credentials zijn niet geconfigureerd voor dit postvak.');
        }

        $expiresAt = $credentials['expires_at'] ?? 0;

        // Token still valid — return without DB hit
        if ($expiresAt - now()->getTimestampMs() > self::REFRESH_BUFFER_MS) {
            return $credentials['access_token'];
        }

        // Token expired or near-expiry — refresh with row-level lock
        return DB::transaction(function () use ($inbox): string {
            /** @var Inbox $freshInbox */
            $freshInbox = Inbox::query()
                ->where('id', $inbox->id)
                ->lockForUpdate()
                ->firstOrFail();

            $freshCredentials = $freshInbox->gmail_credentials;

            // Double-check: another worker may have refreshed while we waited for the lock
            $freshExpiresAt = $freshCredentials['expires_at'] ?? 0;
            if ($freshExpiresAt - now()->getTimestampMs() > self::REFRESH_BUFFER_MS) {
                return $freshCredentials['access_token'];
            }

            if (empty($freshCredentials['refresh_token'])) {
                throw new \RuntimeException('Geen refresh_token beschikbaar. Gmail-verbinding moet opnieuw worden geautoriseerd.');
            }

            $clientId = $freshCredentials['client_id'] ?? config('services.google.client_id');
            $clientSecret = $freshCredentials['client_secret'] ?? config('services.google.client_secret');

            $response = Http::asForm()->post(self::TOKEN_ENDPOINT, [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $freshCredentials['refresh_token'],
                'grant_type' => 'refresh_token',
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Gmail token-vernieuwing mislukt: '.$response->body());
            }

            $tokens = $response->json();

            $updatedCredentials = array_merge($freshCredentials, [
                'access_token' => $tokens['access_token'],
                'expires_at' => now()->getTimestampMs() + ($tokens['expires_in'] * 1000),
            ]);

            // Google may return a new refresh_token (rare, but possible)
            if (isset($tokens['refresh_token'])) {
                $updatedCredentials['refresh_token'] = $tokens['refresh_token'];
            }

            $freshInbox->update(['gmail_credentials' => $updatedCredentials]);

            // Sync the caller's model instance
            $inbox->gmail_credentials = $updatedCredentials;

            return $tokens['access_token'];
        });
    }

    /**
     * Exchange an authorization code for access and refresh tokens.
     *
     * @param  array{client_id: string, client_secret: string}  $credentials
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     */
    public function exchangeAuthCode(string $code, string $redirectUri, array $credentials): array
    {
        $response = Http::asForm()->post(self::TOKEN_ENDPOINT, [
            'code' => $code,
            'client_id' => $credentials['client_id'],
            'client_secret' => $credentials['client_secret'],
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Gmail OAuth-uitwisseling mislukt: '.$response->body());
        }

        return $response->json();
    }

    /**
     * Fetch messages from Gmail API.
     *
     * @return array<int, array<string, mixed>>
     *
     * @see BE-15 for full implementation
     */
    public function fetchMessages(string $accessToken, int $afterTimestampMs): array
    {
        // BE-15: Full Gmail message fetch implementation
        return [];
    }

    /**
     * Send an email via Gmail API.
     *
     * @return array{id: string, threadId: string}
     *
     * @see BE-16 for full implementation
     */
    public function sendEmail(
        string $accessToken,
        string $from,
        string $to,
        string $subject,
        string $body,
        ?string $threadId = null,
        ?string $inReplyTo = null,
    ): array {
        // BE-16: Full Gmail send implementation
        return [];
    }
}
