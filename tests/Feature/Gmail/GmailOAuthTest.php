<?php

use App\Enums\AppRole;
use App\Jobs\ExchangeGmailOAuthJob;
use App\Models\Inbox;
use App\Models\OAuthRedirectWhitelist;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\GmailService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->admin = User::factory()->create();
    UserRole::create(['user_id' => $this->admin->id, 'role' => AppRole::Admin]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->admin->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];

    $this->gmailInbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    $this->redirectUri = 'http://localhost:5173/gmail-callback';

    OAuthRedirectWhitelist::create([
        'uri' => $this->redirectUri,
        'is_active' => true,
    ]);
});

// --- Auth & Middleware ---

test('unauthenticated request returns 401', function () {
    $this->postJson('/api/v1/gmail/oauth/exchange', [
        'code' => 'auth-code',
        'inbox_id' => $this->gmailInbox->id,
        'redirect_uri' => $this->redirectUri,
    ], $this->headers)->assertUnauthorized();
});

test('missing organization header returns 422', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => $this->redirectUri,
        ])->assertStatus(422);
});

test('non-admin returns 403', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)->assertForbidden();
});

// --- Validation ---

test('inbox from another organization returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->gmail()->create([
        'organization_id' => $otherOrg->id,
        'gmail_credentials' => [
            'client_id' => 'other-client-id',
            'client_secret' => 'other-client-secret',
        ],
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $otherInbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)->assertNotFound();
});

test('non-gmail inbox returns 422', function () {
    $dnsInbox = Inbox::factory()->create([
        'organization_id' => $this->org->id,
        'connection_type' => 'dns',
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $dnsInbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Dit postvak is niet van het type Gmail.');
});

test('inbox without client credentials returns 422', function () {
    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [],
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $inbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Gmail client-credentials zijn niet geconfigureerd voor dit postvak.');
});

test('non-whitelisted redirect uri returns 403', function () {
    Http::fake();

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => 'http://evil.example.com/callback',
        ], $this->headers)
        ->assertStatus(403)
        ->assertJsonPath('message', 'Ongeldige redirect URI.');

    Http::assertNothingSent();
});

test('inactive whitelist entry returns 403', function () {
    Http::fake();

    $inactiveUri = 'http://localhost:3000/gmail-callback';
    OAuthRedirectWhitelist::create([
        'uri' => $inactiveUri,
        'is_active' => false,
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => $inactiveUri,
        ], $this->headers)
        ->assertStatus(403)
        ->assertJsonPath('message', 'Ongeldige redirect URI.');

    Http::assertNothingSent();
});

// --- Google Error ---

test('google token endpoint error returns 422', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'expired-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Gmail OAuth-uitwisseling mislukt.');
});

// --- Success ---

test('successful exchange stores tokens and returns success', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
        ]),
    ]);

    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'valid-auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers);

    $response->assertOk()
        ->assertJsonPath('success', true);

    // Verify credentials were stored correctly
    $freshInbox = $this->gmailInbox->fresh();
    $creds = $freshInbox->gmail_credentials;

    expect($creds['access_token'])->toBe('new-access-token');
    expect($creds['refresh_token'])->toBe('new-refresh-token');
    expect($creds['connected'])->toBeTrue();
    expect($creds['expires_at'])->toBeGreaterThan(now()->getTimestampMs());
    // Original client credentials preserved
    expect($creds['client_id'])->toBe('test-client-id');
    expect($creds['client_secret'])->toBe('test-client-secret');
});

test('exchange sends correct parameters to google', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'tok',
            'refresh_token' => 'ref',
            'expires_in' => 3600,
        ]),
    ]);

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'my-auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)
        ->assertOk();

    Http::assertSent(function ($request) {
        return $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code'] === 'my-auth-code'
            && $request['client_id'] === 'test-client-id'
            && $request['client_secret'] === 'test-client-secret'
            && $request['redirect_uri'] === $this->redirectUri
            && $request['grant_type'] === 'authorization_code';
    });
});

// --- refreshTokenIfNeeded ---

test('refreshTokenIfNeeded returns existing token when not expired', function () {
    Http::fake();

    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [
            'client_id' => 'cid',
            'client_secret' => 'csec',
            'access_token' => 'valid-token',
            'refresh_token' => 'ref-token',
            'expires_at' => now()->getTimestampMs() + 600_000, // 10 min from now
            'connected' => true,
        ],
    ]);

    $service = app(GmailService::class);
    $token = $service->refreshTokenIfNeeded($inbox);

    expect($token)->toBe('valid-token');
    Http::assertNothingSent();
});

test('refreshTokenIfNeeded refreshes expired token', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'refreshed-token',
            'expires_in' => 3600,
        ]),
    ]);

    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [
            'client_id' => 'cid',
            'client_secret' => 'csec',
            'access_token' => 'expired-token',
            'refresh_token' => 'ref-token',
            'expires_at' => now()->getTimestampMs() - 1000, // expired
            'connected' => true,
        ],
    ]);

    $service = app(GmailService::class);
    $token = $service->refreshTokenIfNeeded($inbox);

    expect($token)->toBe('refreshed-token');

    // Verify token was persisted
    $freshInbox = $inbox->fresh();
    expect($freshInbox->gmail_credentials['access_token'])->toBe('refreshed-token');
    expect($freshInbox->gmail_credentials['expires_at'])->toBeGreaterThan(now()->getTimestampMs());

    Http::assertSent(function ($request) {
        return $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'ref-token';
    });
});

test('refreshTokenIfNeeded throws when no credentials configured', function () {
    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [],
    ]);

    $service = app(GmailService::class);

    expect(fn () => $service->refreshTokenIfNeeded($inbox))
        ->toThrow(RuntimeException::class, 'Gmail-credentials zijn niet geconfigureerd voor dit postvak.');
});

test('refreshTokenIfNeeded throws when no refresh token available', function () {
    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [
            'client_id' => 'cid',
            'client_secret' => 'csec',
            'access_token' => 'expired-token',
            'expires_at' => now()->getTimestampMs() - 1000,
            'connected' => true,
        ],
    ]);

    $service = app(GmailService::class);

    expect(fn () => $service->refreshTokenIfNeeded($inbox))
        ->toThrow(RuntimeException::class, 'Geen refresh_token beschikbaar');
});

test('refreshTokenIfNeeded throws on google api error', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 401),
    ]);

    $inbox = Inbox::factory()->gmail()->create([
        'organization_id' => $this->org->id,
        'gmail_credentials' => [
            'client_id' => 'cid',
            'client_secret' => 'csec',
            'access_token' => 'expired-token',
            'refresh_token' => 'ref-token',
            'expires_at' => now()->getTimestampMs() - 1000,
            'connected' => true,
        ],
    ]);

    $service = app(GmailService::class);

    expect(fn () => $service->refreshTokenIfNeeded($inbox))
        ->toThrow(RuntimeException::class, 'Gmail token-vernieuwing mislukt');
});

// --- Job Safety Properties ---

test('ExchangeGmailOAuthJob has tries=1 and timeout=30', function () {
    $job = new ExchangeGmailOAuthJob(
        inboxId: '00000000-0000-0000-0000-000000000000',
        code: 'some-code',
        redirectUri: 'http://localhost:5173/gmail-callback',
    );

    expect($job->tries)->toBe(1);
    expect($job->timeout)->toBe(30);
});

// --- Request Validation ---

test('exchange validates required fields', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code', 'inbox_id', 'redirect_uri']);
});

test('exchange validates inbox_id is uuid', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => 'not-a-uuid',
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['inbox_id']);
});

test('exchange validates redirect_uri is url', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => $this->gmailInbox->id,
            'redirect_uri' => 'not-a-url',
        ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['redirect_uri']);
});

test('nonexistent inbox returns 404', function () {
    Http::fake();

    $this->actingAs($this->admin)
        ->postJson('/api/v1/gmail/oauth/exchange', [
            'code' => 'auth-code',
            'inbox_id' => '00000000-0000-0000-0000-000000000000',
            'redirect_uri' => $this->redirectUri,
        ], $this->headers)
        ->assertNotFound();

    Http::assertNothingSent();
});
