<?php

namespace App\Services;

use App\Models\Inbox;
use Carbon\Carbon;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class GmailService
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    private const GMAIL_API_BASE = 'https://gmail.googleapis.com/gmail/v1/users/me';

    private const REFRESH_BUFFER_MS = 300_000; // 5 minutes

    private const MAX_BODY_SIZE = 5_000_000; // 5MB safety limit

    /**
     * Pause before every full message fetch so a large backfill stays well under
     * Gmail's per-user limit (~50 messages.get per second).
     */
    private const FETCH_DELAY_MS = 100;

    /**
     * Blocks in which mail clients wrap the quoted earlier conversation of a reply.
     */
    private const QUOTED_THREAD_SELECTORS = '.gmail_quote_container, .gmail_quote, .velo-mail-quote, blockquote[type="cite"], .moz-cite-prefix, .yahoo_quoted';

    /**
     * Outlook marks where the quoted conversation starts; everything after it is quote.
     */
    private const OUTLOOK_REPLY_SEPARATOR_SELECTORS = '#appendonsend, #divRplyFwdMsg, #mail-editor-reference-message-container';

    /**
     * The "On … wrote:" line a mail client puts above a quoted reply, in English or Dutch.
     */
    private const ATTRIBUTION_PATTERN = '/^(On\s.+\swrote:|Op\s.+\s(schreef|geschreven)\s?.*:)$/is';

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

            Log::channel('gmail')->info("Token vernieuwd voor inbox {$inbox->id}");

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
     * Fetch messages from Gmail API with pagination.
     *
     * @param  (\Closure(string): bool)|null  $shouldFetch  return false to skip fetching a message id
     * @param  (\Closure(array<int, array<string, mixed>>): void)|null  $onPage  receives each page of fetched messages
     *                                                                           as soon as it is complete; those messages are
     *                                                                           then left out of the returned list
     * @return array{messages: array<int, array<string, mixed>>, historyId: string|null}
     */
    public function fetchMessages(string $accessToken, int $afterTimestampMs, ?\Closure $shouldFetch = null, ?\Closure $onPage = null): array
    {
        $afterSeconds = intdiv($afterTimestampMs, 1000);
        $messages = [];
        $pageToken = null;

        // messages.list does not return a historyId, so read the mailbox's current
        // one up front. Taking it before listing means mail arriving during the
        // backfill is picked up by the next incremental sync instead of being lost.
        $historyId = $this->fetchCurrentHistoryId($accessToken);

        do {
            $params = [
                'q' => "after:{$afterSeconds}",
                'maxResults' => 100,
            ];

            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }

            $response = Http::withToken($accessToken)
                ->get(self::GMAIL_API_BASE.'/messages', $params);

            $this->throwIfRateLimited($response);

            if (! $response->successful()) {
                throw new \RuntimeException('Gmail berichten ophalen mislukt: '.$response->body());
            }

            $data = $response->json();
            $messageIds = $data['messages'] ?? [];

            $pageMessages = [];

            foreach ($messageIds as $messageRef) {
                if ($shouldFetch !== null && ! $shouldFetch($messageRef['id'])) {
                    continue;
                }

                $fullMessage = $this->fetchFullMessage($accessToken, $messageRef['id']);
                if ($fullMessage) {
                    $pageMessages[] = $fullMessage;
                }
            }

            if ($onPage !== null) {
                $onPage($pageMessages);
            } else {
                array_push($messages, ...$pageMessages);
            }

            $pageToken = $data['nextPageToken'] ?? null;
        } while ($pageToken);

        return ['messages' => $messages, 'historyId' => $historyId];
    }

    /**
     * Fetch the mailbox's current historyId via users.getProfile.
     */
    private function fetchCurrentHistoryId(string $accessToken): ?string
    {
        $response = Http::withToken($accessToken)->get(self::GMAIL_API_BASE.'/profile');

        $this->throwIfRateLimited($response);

        if (! $response->successful()) {
            throw new \RuntimeException('Gmail profiel ophalen mislukt: '.$response->body());
        }

        $historyId = $response->json('historyId');

        return $historyId !== null ? (string) $historyId : null;
    }

    /**
     * Fetch message IDs changed since a given historyId using Gmail History API.
     *
     * Returns null when the historyId is expired/invalid (404/410), signalling
     * the caller should fall back to a full backfill.
     *
     * @return array{messageIds: string[], historyId: string}|null
     */
    public function fetchHistory(string $accessToken, string $startHistoryId): ?array
    {
        $messageIds = [];
        $pageToken = null;
        $historyId = null;

        do {
            $params = [
                'startHistoryId' => $startHistoryId,
                'historyTypes' => 'messageAdded',
                'maxResults' => 100,
            ];

            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }

            $response = Http::withToken($accessToken)
                ->get(self::GMAIL_API_BASE.'/history', $params);

            $this->throwIfRateLimited($response);

            // 404/410 means the historyId is expired — caller should full-backfill
            if (in_array($response->status(), [404, 410], true)) {
                return null;
            }

            if (! $response->successful()) {
                throw new \RuntimeException('Gmail history ophalen mislukt: '.$response->body());
            }

            $data = $response->json();

            if (isset($data['historyId'])) {
                $historyId = $data['historyId'];
            }

            foreach ($data['history'] ?? [] as $record) {
                foreach ($record['messagesAdded'] ?? [] as $added) {
                    $messageIds[] = $added['message']['id'];
                }
            }

            $pageToken = $data['nextPageToken'] ?? null;
        } while ($pageToken);

        return [
            'messageIds' => array_unique($messageIds),
            'historyId' => $historyId ?? $startHistoryId,
        ];
    }

    /**
     * Fetch a single full message from Gmail API.
     *
     * Connection resets are retried; if the message still can't be fetched it is
     * skipped (null) so one flaky request doesn't abort the whole inbox sync.
     *
     * @return array<string, mixed>|null
     */
    public function fetchFullMessage(string $accessToken, string $messageId): ?array
    {
        Sleep::for(self::FETCH_DELAY_MS)->milliseconds();

        try {
            $response = Http::withToken($accessToken)
                ->retry(3, 500, fn (\Throwable $e): bool => $e instanceof ConnectionException, throw: false)
                ->get(self::GMAIL_API_BASE."/messages/{$messageId}", [
                    'format' => 'full',
                ]);
        } catch (ConnectionException $e) {
            Log::channel('gmail')->warning("Gmail bericht ophalen mislukt na herhaalde pogingen: {$messageId}", [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $this->throwIfRateLimited($response);

        if (! $response->successful()) {
            Log::channel('gmail')->warning("Gmail bericht ophalen mislukt: {$messageId}", [
                'status' => $response->status(),
            ]);

            return null;
        }

        return $response->json();
    }

    /**
     * Extract the HTML or plain-text body from a Gmail message, resolving inline images.
     */
    public function extractMessageBody(array $message, string $accessToken): string
    {
        /** @var list<string> $htmlParts */
        $htmlParts = [];
        /** @var list<string> $textParts */
        $textParts = [];
        /** @var array<string, array{mimeType: string, data: string}> $inlineImages */
        $inlineImages = [];

        $payload = $message['payload'] ?? [];
        $this->walkPayloadParts($payload, $accessToken, $message['id'], $htmlParts, $textParts, $inlineImages);

        // If no parts found, check top-level payload body
        if (empty($htmlParts) && empty($textParts)) {
            $bodyData = $payload['body']['data'] ?? null;
            if ($bodyData) {
                $decoded = $this->decodeBase64($bodyData);
                $mimeType = $payload['mimeType'] ?? 'text/plain';
                if (str_contains($mimeType, 'html')) {
                    $htmlParts[] = $decoded;
                } else {
                    $textParts[] = $decoded;
                }
            }
        }

        $body = implode('', $htmlParts) ?: implode("\n", $textParts);

        // Replace cid: references with data: URIs
        foreach ($inlineImages as $contentId => $image) {
            $dataUri = "data:{$image['mimeType']};base64,{$image['data']}";
            $pattern = '/cid:'.preg_quote($contentId, '/').'/i';
            $body = preg_replace($pattern, $dataUri, $body);
        }

        // 5MB safety limit
        if (strlen($body) > self::MAX_BODY_SIZE) {
            $body = mb_substr($body, 0, self::MAX_BODY_SIZE);
        }

        return $body ?: ($message['snippet'] ?? '');
    }

    /**
     * Recursively walk Gmail MIME payload parts to extract content and inline images.
     *
     * @param  list<string>  $htmlParts
     * @param  list<string>  $textParts
     * @param  array<string, array{mimeType: string, data: string}>  $inlineImages
     */
    private function walkPayloadParts(
        array $part,
        string $accessToken,
        string $messageId,
        array &$htmlParts,
        array &$textParts,
        array &$inlineImages,
    ): void {
        $mimeType = $part['mimeType'] ?? '';
        $headers = collect($part['headers'] ?? [])
            ->keyBy(fn (array $h): string => strtolower($h['name']));

        if ($mimeType === 'text/html') {
            $data = $part['body']['data'] ?? null;
            if ($data) {
                $htmlParts[] = $this->decodeBase64($data);
            }
        } elseif ($mimeType === 'text/plain' && empty($htmlParts)) {
            $data = $part['body']['data'] ?? null;
            if ($data) {
                $textParts[] = $this->decodeBase64($data);
            }
        } elseif (str_starts_with($mimeType, 'image/') && $headers->has('content-id')) {
            $contentId = trim($headers['content-id']['value'] ?? '', '<>');
            if ($contentId !== '') {
                $imageData = $part['body']['data'] ?? null;
                $attachmentId = $part['body']['attachmentId'] ?? null;

                if ($imageData) {
                    $imageData = strtr($imageData, '-_', '+/');
                } elseif ($attachmentId) {
                    $imageData = $this->fetchAttachment($accessToken, $messageId, $attachmentId);
                }

                if ($imageData) {
                    $inlineImages[$contentId] = [
                        'mimeType' => $mimeType,
                        'data' => $imageData,
                    ];
                }
            }
        }

        // Recurse into nested parts
        foreach ($part['parts'] ?? [] as $subPart) {
            $this->walkPayloadParts($subPart, $accessToken, $messageId, $htmlParts, $textParts, $inlineImages);
        }
    }

    /**
     * Fetch an attachment from Gmail API and return URL-safe base64 converted to standard base64.
     */
    private function fetchAttachment(string $accessToken, string $messageId, string $attachmentId): ?string
    {
        $response = Http::withToken($accessToken)
            ->get(self::GMAIL_API_BASE."/messages/{$messageId}/attachments/{$attachmentId}");

        $this->throwIfRateLimited($response);

        if (! $response->successful()) {
            Log::channel('gmail')->warning("Gmail bijlage ophalen mislukt: {$attachmentId}", [
                'messageId' => $messageId,
            ]);

            return null;
        }

        $data = $response->json('data');

        return $data ? strtr($data, '-_', '+/') : null;
    }

    /**
     * Decode Gmail's URL-safe base64 encoding to UTF-8 string.
     */
    /**
     * Stop on a 429 instead of carrying on: every further call while Gmail is
     * blocking the inbox pushes its "Retry after" further into the future.
     *
     * @throws GmailRateLimitedException
     */
    private function throwIfRateLimited(Response $response): void
    {
        if ($response->status() !== 429) {
            return;
        }

        $retryAfter = preg_match('/Retry after (\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z)/', $response->body(), $matches)
            ? Carbon::parse($matches[1])
            : now()->addMinutes(15);

        throw new GmailRateLimitedException($retryAfter);
    }

    /**
     * Remove the quoted earlier conversation that a mail client appends to a reply,
     * so only the sender's new text remains. The thread itself already lives in Velo.
     *
     * Returns the original body when nothing would be left after stripping.
     */
    public function stripQuotedThread(string $body): string
    {
        $isHtml = preg_match('/<\/?(html|body|div|p|br|span|table|blockquote|a|b|i|u|strong|em|ul|ol|li|img|font|hr|h[1-6])\b[^>]*>/i', $body) === 1;
        $stripped = $isHtml ? $this->stripQuotedHtml($body) : $this->stripQuotedPlainText($body);

        $remainingText = trim(html_entity_decode(strip_tags($stripped), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{00A0}");

        return $remainingText === '' ? $body : $stripped;
    }

    private function stripQuotedHtml(string $body): string
    {
        $document = HTMLDocument::createFromString($body, LIBXML_NOERROR);
        $quoteSelectors = self::QUOTED_THREAD_SELECTORS.', '.self::OUTLOOK_REPLY_SEPARATOR_SELECTORS;

        if ($document->querySelector($quoteSelectors) === null) {
            return $body;
        }

        foreach ($document->querySelectorAll(self::QUOTED_THREAD_SELECTORS) as $quote) {
            if (! $quote->isConnected) {
                continue;
            }

            $this->removeAttributionBefore($quote);
            $quote->remove();
        }

        foreach ($document->querySelectorAll(self::OUTLOOK_REPLY_SEPARATOR_SELECTORS) as $separator) {
            if (! $separator->isConnected) {
                continue;
            }

            if ($separator->previousElementSibling?->tagName === 'HR') {
                $separator->previousElementSibling->remove();
            }

            while ($separator->nextSibling !== null) {
                $separator->nextSibling->remove();
            }

            $separator->remove();
        }

        if (preg_match('/<html[\s>]/i', $body) === 1) {
            return $document->saveHtml();
        }

        return $document->body?->innerHTML ?? $body;
    }

    /**
     * Apple Mail puts the "On … wrote:" line right before the quote instead of inside it.
     */
    private function removeAttributionBefore(Element $quote): void
    {
        while (($previous = $quote->previousElementSibling) !== null
            && preg_match(self::ATTRIBUTION_PATTERN, trim($previous->textContent ?? '')) === 1) {
            $previous->remove();
        }
    }

    private function stripQuotedPlainText(string $body): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $body);

        foreach ($lines as $index => $line) {
            $trimmedLine = trim($line);

            if (str_starts_with($trimmedLine, '>')
                || preg_match(self::ATTRIBUTION_PATTERN, $trimmedLine) === 1
                || preg_match('/^-{2,}\s*(Original Message|Oorspronkelijk bericht)\s*-{2,}$/i', $trimmedLine) === 1) {
                return rtrim(implode("\n", array_slice($lines, 0, $index)));
            }
        }

        return $body;
    }

    private function decodeBase64(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'));
    }

    /**
     * Fetch the RFC 2822 Message-ID header from a Gmail message.
     *
     * Gmail's API message ID (e.g. "18d8f3c...") differs from the RFC 2822
     * Message-ID header (e.g. "<CADVnQy...@mail.gmail.com>"). Email threading
     * via In-Reply-To/References requires the RFC header value.
     */
    public function fetchMessageIdHeader(string $accessToken, string $gmailMessageId): ?string
    {
        $response = Http::withToken($accessToken)
            ->get(self::GMAIL_API_BASE."/messages/{$gmailMessageId}", [
                'format' => 'metadata',
                'metadataHeaders' => 'Message-ID',
            ]);

        if (! $response->successful()) {
            return null;
        }

        $headers = $response->json('payload.headers', []);
        foreach ($headers as $header) {
            if (strtolower($header['name']) === 'message-id') {
                return $header['value'];
            }
        }

        return null;
    }

    /**
     * Send an email via Gmail API.
     *
     * Constructs an RFC 2822 email with multipart/alternative (plain + HTML)
     * and sends it via the Gmail messages.send endpoint.
     *
     * @return array<string, mixed>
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
        $boundary = 'boundary_'.time();
        $plainText = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = [
            "From: {$from}",
            "To: {$to}",
            'Subject: '.$this->encodeSubject($subject),
            'MIME-Version: 1.0',
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        ];

        if ($inReplyTo) {
            $lines[] = "In-Reply-To: {$inReplyTo}";
            $lines[] = "References: {$inReplyTo}";
        }

        $lines = array_merge($lines, [
            '',
            "--{$boundary}",
            'Content-Type: text/plain; charset="UTF-8"',
            '',
            $plainText,
            '',
            "--{$boundary}",
            'Content-Type: text/html; charset="UTF-8"',
            '',
            $body,
            '',
            "--{$boundary}--",
        ]);

        $raw = rtrim(strtr(base64_encode(implode("\r\n", $lines)), '+/', '-_'), '=');

        $payload = ['raw' => $raw];
        if ($threadId) {
            $payload['threadId'] = $threadId;
        }

        $response = Http::withToken($accessToken)
            ->post(self::GMAIL_API_BASE.'/messages/send', $payload);

        if (! $response->successful()) {
            throw new \RuntimeException('Gmail verzending mislukt: '.$response->body());
        }

        return $response->json();
    }

    /**
     * Mail headers are ASCII only and end at a line break, so other characters are
     * encoded (RFC 2047) and line breaks become a space.
     */
    private function encodeSubject(string $subject): string
    {
        $singleLine = (string) preg_replace('/\s*[\r\n]+\s*/', ' ', $subject);

        if (mb_check_encoding($singleLine, 'ASCII')) {
            return $singleLine;
        }

        return mb_encode_mimeheader($singleLine, 'UTF-8', 'B', "\r\n", strlen('Subject: '));
    }
}
