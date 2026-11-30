<?php

use App\Services\GmailRateLimitedException;
use App\Services\GmailService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

test('fetchFullMessage throws GmailRateLimitedException with the retry time on a 429', function () {
    Http::fake(['gmail.googleapis.com/*' => Http::response(
        ['error' => ['code' => 429, 'message' => 'User-rate limit exceeded.  Retry after 2026-11-30T13:42:21.919Z']], 429
    )]);

    expect(fn () => app(GmailService::class)->fetchFullMessage('token', 'msg-1'))
        ->toThrow(function (GmailRateLimitedException $e) {
            expect($e->retryAfter->toIso8601ZuluString())->toBe('2026-11-30T13:42:21Z');
        });
});

test('reads the retry time from a compact 429 body with a later capital Z', function () {
    Http::fake(['gmail.googleapis.com/*' => Http::response(
        '{"error":{"message":"Retry after 2026-11-30T13:42:21.919Z","status":"RESOURCE_EXHAUSTED_Z"}}', 429
    )]);

    expect(fn () => app(GmailService::class)->fetchFullMessage('token', 'msg-1'))
        ->toThrow(function (GmailRateLimitedException $e) {
            expect($e->retryAfter->toIso8601ZuluString())->toBe('2026-11-30T13:42:21Z');
        });
});

test('falls back to fifteen minutes when the 429 body has no retry time', function () {
    $this->freezeTime();
    Http::fake(['gmail.googleapis.com/*' => Http::response(['error' => ['code' => 429]], 429)]);

    expect(fn () => app(GmailService::class)->fetchFullMessage('token', 'msg-1'))
        ->toThrow(function (GmailRateLimitedException $e) {
            expect($e->retryAfter->equalTo(now()->addMinutes(15)))->toBeTrue();
        });
});

test('fetchMessages throws GmailRateLimitedException when the profile call is rate limited', function () {
    Http::fake(['gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['error' => ['code' => 429]], 429)]);

    expect(fn () => app(GmailService::class)->fetchMessages('token', now()->subDay()->getTimestampMs()))
        ->toThrow(GmailRateLimitedException::class);
});

test('fetchMessages throws GmailRateLimitedException when listing messages is rate limited', function () {
    Http::fake([
        'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['historyId' => '1']),
        'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['error' => ['code' => 429]], 429),
    ]);

    expect(fn () => app(GmailService::class)->fetchMessages('token', now()->subDay()->getTimestampMs()))
        ->toThrow(GmailRateLimitedException::class);
});

test('fetchHistory throws GmailRateLimitedException on a 429', function () {
    Http::fake(['gmail.googleapis.com/gmail/v1/users/me/history?*' => Http::response(['error' => ['code' => 429]], 429)]);

    expect(fn () => app(GmailService::class)->fetchHistory('token', '123'))
        ->toThrow(GmailRateLimitedException::class);
});

test('extractMessageBody throws GmailRateLimitedException when an inline image is rate limited', function () {
    Http::fake(['gmail.googleapis.com/gmail/v1/users/me/messages/msg-1/attachments/*' => Http::response(['error' => ['code' => 429]], 429)]);

    $message = [
        'id' => 'msg-1',
        'payload' => [
            'mimeType' => 'multipart/related',
            'parts' => [
                ['mimeType' => 'text/html', 'body' => ['data' => base64_encode('<img src="cid:logo">')]],
                [
                    'mimeType' => 'image/png',
                    'headers' => [['name' => 'Content-ID', 'value' => '<logo>']],
                    'body' => ['attachmentId' => 'att-1'],
                ],
            ],
        ],
    ];

    expect(fn () => app(GmailService::class)->extractMessageBody($message, 'token'))
        ->toThrow(GmailRateLimitedException::class);
});

test('fetchFullMessage still returns null on a non-429 error', function () {
    Http::fake(['gmail.googleapis.com/*' => Http::response([], 500)]);

    expect(app(GmailService::class)->fetchFullMessage('token', 'msg-1'))->toBeNull();
});

test('fetchFullMessage pauses before calling gmail', function () {
    Sleep::fake();
    Http::fake(['gmail.googleapis.com/*' => Http::response(['id' => 'msg-1'])]);

    app(GmailService::class)->fetchFullMessage('token', 'msg-1');

    Sleep::assertSlept(fn ($duration): bool => $duration->totalMilliseconds === 100.0, 1);
});

test('fetchMessages does not fetch messages the callback rejects', function () {
    Sleep::fake();
    Http::fake([
        'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['historyId' => '1']),
        'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => [
            ['id' => 'known', 'threadId' => 't1'],
            ['id' => 'new', 'threadId' => 't2'],
        ]]),
        'gmail.googleapis.com/gmail/v1/users/me/messages/new?*' => Http::response(['id' => 'new']),
    ]);

    $result = app(GmailService::class)->fetchMessages('token', 0, fn (string $id): bool => $id !== 'known');

    expect(collect($result['messages'])->pluck('id')->all())->toBe(['new']);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/messages/known'));
});
