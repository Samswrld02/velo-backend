<?php

use App\Jobs\HandlePostmarkInboundJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

afterEach(function () {
    app()->detectEnvironment(fn () => 'testing');
});

test('dispatches HandlePostmarkInboundJob and returns 200', function () {
    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
        'Subject' => 'Help needed',
        'TextBody' => 'I have a problem.',
    ])->assertOk()
        ->assertJson(['status' => 'accepted']);

    Queue::assertPushed(HandlePostmarkInboundJob::class, function ($job) {
        return $job->payload['From'] === 'customer@example.com'
            && $job->payload['Subject'] === 'Help needed';
    });
});

test('does not require authentication', function () {
    $this->postJson('/api/v1/webhooks/postmark/inbound', [])
        ->assertOk();
});

test('dispatches job on email queue', function () {
    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'test@example.com',
    ]);

    Queue::assertPushed(HandlePostmarkInboundJob::class, function ($job) {
        return $job->queue === 'email';
    });
});

// Webhook HMAC-SHA256 signature verification tests

test('accepts request with valid HMAC signature when webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    $payload = [
        'From' => 'customer@example.com',
        'Subject' => 'Help needed',
    ];
    $body = json_encode($payload);
    $signature = base64_encode(hash_hmac('sha256', $body, 'test-webhook-token', true));

    $this->postJson('/api/v1/webhooks/postmark/inbound', $payload, [
        'X-Postmark-Signature' => $signature,
    ])->assertOk()
        ->assertJson(['status' => 'accepted']);

    Queue::assertPushed(HandlePostmarkInboundJob::class);
});

test('rejects request with invalid signature when webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ], [
        'X-Postmark-Signature' => 'invalid-signature',
    ])->assertUnauthorized()
        ->assertJson(['message' => 'Invalid webhook signature.']);

    Queue::assertNothingPushed();
});

test('rejects request with missing signature when webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ])->assertUnauthorized()
        ->assertJson(['message' => 'Missing webhook signature.']);

    Queue::assertNothingPushed();
});

test('rejects request with valid signature but tampered body', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    // Compute signature for the original payload
    $originalPayload = ['From' => 'customer@example.com', 'Subject' => 'Original'];
    $signature = base64_encode(hash_hmac('sha256', json_encode($originalPayload), 'test-webhook-token', true));

    // Send a different payload with the original signature
    $tamperedPayload = ['From' => 'attacker@evil.com', 'Subject' => 'Injected ticket'];

    $this->postJson('/api/v1/webhooks/postmark/inbound', $tamperedPayload, [
        'X-Postmark-Signature' => $signature,
    ])->assertUnauthorized()
        ->assertJson(['message' => 'Invalid webhook signature.']);

    Queue::assertNothingPushed();
});

test('accepts request without signature when no webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', null);

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ])->assertOk();

    Queue::assertPushed(HandlePostmarkInboundJob::class);
});

test('logs warning when webhook token is empty in non-local environment', function () {
    Log::spy();

    Config::set('services.postmark.webhook_token', null);
    app()->detectEnvironment(fn () => 'production');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ])->assertOk();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message) {
            return str_contains($message, 'POSTMARK_WEBHOOK_TOKEN is empty');
        });
});

test('does not log warning when webhook token is empty in local environment', function () {
    Log::spy();

    Config::set('services.postmark.webhook_token', null);
    app()->detectEnvironment(fn () => 'local');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ])->assertOk();

    Log::shouldNotHaveReceived('warning');
});
