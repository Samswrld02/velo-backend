<?php

use App\Jobs\HandlePostmarkInboundJob;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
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

// Webhook signature verification tests

test('accepts request with valid token when webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
        'Subject' => 'Help needed',
    ], [
        'X-Postmark-Webhook-Token' => 'test-webhook-token',
    ])->assertOk()
        ->assertJson(['status' => 'accepted']);

    Queue::assertPushed(HandlePostmarkInboundJob::class);
});

test('rejects request with invalid token when webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ], [
        'X-Postmark-Webhook-Token' => 'wrong-token',
    ])->assertUnauthorized()
        ->assertJson(['message' => 'Invalid webhook signature.']);

    Queue::assertNothingPushed();
});

test('rejects request with missing token when webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', 'test-webhook-token');

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ])->assertUnauthorized()
        ->assertJson(['message' => 'Missing webhook signature.']);

    Queue::assertNothingPushed();
});

test('accepts request without token when no webhook token is configured', function () {
    Config::set('services.postmark.webhook_token', null);

    $this->postJson('/api/v1/webhooks/postmark/inbound', [
        'From' => 'customer@example.com',
    ])->assertOk();

    Queue::assertPushed(HandlePostmarkInboundJob::class);
});
