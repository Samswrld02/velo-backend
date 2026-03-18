<?php

use App\Jobs\HandlePostmarkInboundJob;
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
