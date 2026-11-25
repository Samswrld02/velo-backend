<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

// ---------------------------------------------------------------------------
// POST /forgot-password
// ---------------------------------------------------------------------------

test('forgot-password with valid email returns 200 with neutral message', function () {
    Notification::fake();
    $user = User::factory()->create();

    $response = $this->postJson('/api/v1/forgot-password', [
        'email' => $user->email,
    ]);

    $response->assertOk()
        ->assertJsonPath('message', 'Als dit e-mailadres bij ons bekend is, ontvangt u een herstelmail.');
});

test('forgot-password sends a reset link pointing to the frontend', function () {
    Notification::fake();
    config(['app.frontend_url' => 'http://frontend.test']);
    $user = User::factory()->create(['email' => 'jan+velo@example.com']);

    $this->postJson('/api/v1/forgot-password', [
        'email' => $user->email,
    ])->assertOk();

    // Notification::fake() bouwt de mail niet, dus we roepen toMail() zelf aan.
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $expectedUrl = 'http://frontend.test/reset-password?token='.$notification->token
            .'&email='.urlencode('jan+velo@example.com');

        return $notification->toMail($user)->actionUrl === $expectedUrl;
    });
});

test('forgot-password with unknown email returns same 200 neutral message', function () {
    Notification::fake();

    $response = $this->postJson('/api/v1/forgot-password', [
        'email' => 'unknown@example.com',
    ]);

    $response->assertOk()
        ->assertJsonPath('message', 'Als dit e-mailadres bij ons bekend is, ontvangt u een herstelmail.');
});

test('forgot-password with invalid email returns 422 validation error', function () {
    $response = $this->postJson('/api/v1/forgot-password', [
        'email' => 'not-an-email',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

test('forgot-password with missing email returns 422 validation error', function () {
    $response = $this->postJson('/api/v1/forgot-password', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

test('forgot-password returns 429 after exceeding rate limit', function () {
    Notification::fake();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/forgot-password', [
            'email' => 'test@example.com',
        ]);
    }

    $response = $this->postJson('/api/v1/forgot-password', [
        'email' => 'test@example.com',
    ]);

    $response->assertStatus(429)
        ->assertJsonPath('message', 'Te veel verzoeken. Probeer het over een minuut opnieuw.')
        ->assertJsonPath('code', 'RATE_LIMIT_EXCEEDED')
        ->assertHeader('Retry-After');
});

// ---------------------------------------------------------------------------
// POST /reset-password
// ---------------------------------------------------------------------------

test('reset-password with valid token resets the password and returns 200', function () {
    $user = User::factory()->create();
    $token = Password::createToken($user);

    $response = $this->postJson('/api/v1/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ]);

    $response->assertOk()
        ->assertJsonPath('message', 'Uw wachtwoord is opnieuw ingesteld.');

    expect(Hash::check('new-password-123', $user->fresh()->getRawOriginal('password')))->toBeTrue();
});

test('reset-password with invalid token returns 422', function () {
    $user = User::factory()->create();

    $response = $this->postJson('/api/v1/reset-password', [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('message', 'Het wachtwoordhersteltoken is ongeldig of verlopen.')
        ->assertJsonPath('code', 'INVALID_PASSWORD_RESET_TOKEN');
});

test('reset-password with unknown email returns 422 with same token error', function () {
    $response = $this->postJson('/api/v1/reset-password', [
        'token' => 'some-token',
        'email' => 'nonexistent@example.com',
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('code', 'INVALID_PASSWORD_RESET_TOKEN');
});

test('reset-password with validation errors returns 422 with VALIDATION_ERROR code', function () {
    $response = $this->postJson('/api/v1/reset-password', []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['token', 'email', 'password'])
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

test('reset-password with mismatched password confirmation returns 422', function () {
    $user = User::factory()->create();
    $token = Password::createToken($user);

    $response = $this->postJson('/api/v1/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'new-password-123',
        'password_confirmation' => 'different-password',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password'])
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});
