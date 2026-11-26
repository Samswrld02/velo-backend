<?php

use App\Models\User;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');
});

test('login asks for a two-factor challenge when the user has confirmed 2fa', function () {
    $user = User::factory()->withTwoFactor()->create();

    $response = $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertOk()
        ->assertExactJson(['two_factor' => true])
        ->assertSessionHas('login.id', $user->id);

    $this->assertGuest();
});

test('login skips the challenge when 2fa was enabled but never confirmed', function () {
    $user = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null]);

    $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertOk()->assertJsonPath('user.id', $user->id);

    $this->assertAuthenticatedAs($user);
});

test('login rejects an inactive 2fa user before starting the challenge', function () {
    $user = User::factory()->withTwoFactor()->create(['active' => false]);

    $this->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertForbidden()
        ->assertJsonPath('code', 'ACCOUNT_DEACTIVATED')
        ->assertSessionMissing('login.id');

    $this->assertGuest();
});

test('the challenge logs the user in with a valid authenticator code', function () {
    $google2fa = new Google2FA;
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->withTwoFactor($secret)->create();

    $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password']);

    $this->postJson('/api/auth/two-factor-challenge', [
        'code' => $google2fa->getCurrentOtp($secret),
    ])->assertNoContent();

    $this->assertAuthenticatedAs($user);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('two_factor_enabled', true);
});

test('the challenge logs the user in with a recovery code and replaces it', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password']);

    $this->postJson('/api/auth/two-factor-challenge', [
        'recovery_code' => 'recovery-code-one',
    ])->assertNoContent();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->recoveryCodes())
        ->not->toContain('recovery-code-one')
        ->toContain('recovery-code-two');
});

test('the challenge rejects an invalid code', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password']);

    $this->postJson('/api/auth/two-factor-challenge', ['code' => '000000'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');

    $this->assertGuest();
});

test('the challenge is unavailable without a pending login', function () {
    $this->postJson('/api/auth/two-factor-challenge', ['code' => '123456'])
        ->assertUnprocessable();

    $this->assertGuest();
});

test('a user can enable and confirm 2fa', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->postJson('/api/auth/user/confirm-password', ['password' => 'password'])->assertCreated();
    $this->postJson('/api/auth/user/two-factor-authentication')->assertOk();

    $this->getJson('/api/auth/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg', 'url']);
    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();

    $secret = Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret);

    $this->postJson('/api/auth/user/confirmed-two-factor-authentication', [
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertOk();

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
    $this->getJson('/api/auth/user/two-factor-recovery-codes')->assertOk()->assertJsonCount(8);
});

test('enabling 2fa requires a recently confirmed password', function () {
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/auth/user/two-factor-authentication')->assertStatus(423);
});

test('a user can disable 2fa', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user);

    $this->postJson('/api/auth/user/confirm-password', ['password' => 'password']);
    $this->deleteJson('/api/auth/user/two-factor-authentication')->assertOk();

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

test('the 2fa secret and recovery codes are never serialized', function () {
    $user = User::factory()->withTwoFactor()->create();

    expect($user->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes']);
});

test('fortify login rejects inactive users', function () {
    $user = User::factory()->create(['active' => false]);

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertUnprocessable();

    $this->assertGuest();
});

test('fortify registration and password reset routes are disabled', function (string $uri) {
    $this->postJson($uri)->assertNotFound();
})->with(['/api/auth/register', '/api/auth/forgot-password', '/api/auth/reset-password']);

test('the spa may call the fortify 2fa routes cross-origin', function (string $uri) {
    $this->call('OPTIONS', $uri, server: [
        'HTTP_ORIGIN' => config('app.frontend_url'),
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])->assertHeader('Access-Control-Allow-Origin', config('app.frontend_url'))
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
})->with(['/api/auth/two-factor-challenge', '/api/auth/user/two-factor-authentication', '/api/auth/user/two-factor-qr-code', '/api/auth/user/confirm-password']);
