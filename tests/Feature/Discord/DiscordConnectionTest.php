<?php

use App\Enums\SocialProvider;
use App\Models\User;
use App\Models\UserProvider;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(function () {
    config(['app.frontend_url' => 'http://frontend.test']);

    $this->user = User::factory()->create();
});

/**
 * Request the discord redirect with the real provider and return the authorize URL query.
 *
 * @return array<string, string>
 */
function discordAuthorizeQuery(): array
{
    config([
        'services.discord.client_id' => 'test-client-id',
        'services.discord.client_secret' => 'test-client-secret',
        'services.discord.redirect' => 'http://backend.test/auth/discord/callback',
    ]);

    $location = test()->actingAs(test()->user)
        ->get(route('auth.discord.redirect'))
        ->assertRedirect()
        ->headers->get('Location');

    expect($location)->toStartWith('https://discord.com/api/oauth2/authorize');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

test('an authenticated user is redirected to discord', function () {
    Socialite::fake('discord');

    $this->actingAs($this->user)
        ->get(route('auth.discord.redirect'))
        ->assertRedirect('https://socialite.fake/discord/authorize');
});

test('the discord redirect always asks the user for consent', function () {
    expect(discordAuthorizeQuery())->not->toHaveKey('prompt');
});

test('the discord redirect only requests the identify scope', function () {
    expect(discordAuthorizeQuery()['scope'])->toBe('identify');
});

test('a guest cannot start the discord connection', function () {
    $this->get(route('auth.discord.redirect'))
        ->assertRedirect('http://frontend.test/login');
});

test('the callback links the discord account to the authenticated user', function () {
    Socialite::fake('discord', SocialiteUser::fake([
        'id' => '123456789012345678',
        'nickname' => 'sam',
        'avatar' => 'https://cdn.discordapp.com/avatars/123/abc.png',
    ]));

    $this->actingAs($this->user)
        ->get(route('auth.discord.callback'))
        ->assertRedirect('http://frontend.test/integrations?discord=connected');

    $discordAccount = $this->user->fresh()->discordAccount;

    expect($discordAccount)->not->toBeNull()
        ->and($discordAccount->provider)->toBe(SocialProvider::Discord)
        ->and($discordAccount->provider_user_id)->toBe('123456789012345678')
        ->and($discordAccount->nickname)->toBe('sam')
        ->and($discordAccount->avatar)->toBe('https://cdn.discordapp.com/avatars/123/abc.png');
});

test('linking again updates the existing discord account instead of creating a new one', function () {
    UserProvider::factory()->discord()->for($this->user)->create([
        'provider_user_id' => '111',
        'nickname' => 'old-name',
    ]);

    Socialite::fake('discord', SocialiteUser::fake([
        'id' => '222',
        'nickname' => 'new-name',
    ]));

    $this->actingAs($this->user)
        ->get(route('auth.discord.callback'))
        ->assertRedirect('http://frontend.test/integrations?discord=connected');

    expect($this->user->providers()->count())->toBe(1)
        ->and($this->user->fresh()->discordAccount->provider_user_id)->toBe('222')
        ->and($this->user->fresh()->discordAccount->nickname)->toBe('new-name');
});

test('a discord account linked to another user cannot be linked again', function () {
    $otherUser = User::factory()->create();
    UserProvider::factory()->discord()->for($otherUser)->create(['provider_user_id' => '123']);

    Socialite::fake('discord', SocialiteUser::fake(['id' => '123']));

    $this->actingAs($this->user)
        ->get(route('auth.discord.callback'))
        ->assertRedirect('http://frontend.test/integrations?discord=taken');

    expect($this->user->fresh()->discordAccount)->toBeNull()
        ->and($otherUser->fresh()->discordAccount->provider_user_id)->toBe('123');
});

test('a failed or cancelled discord flow redirects back with an error', function (Throwable $exception) {
    Socialite::fake('discord', fn () => throw $exception);

    $this->actingAs($this->user)
        ->get(route('auth.discord.callback'))
        ->assertRedirect('http://frontend.test/integrations?discord=error');

    expect($this->user->fresh()->discordAccount)->toBeNull();
})->with([
    'invalid state' => fn () => new InvalidStateException,
    'access denied' => fn () => new ClientException('denied', new Request('POST', 'https://discord.com/api/oauth2/token'), new Response(400)),
]);

test('a guest cannot hit the discord callback', function () {
    $this->get(route('auth.discord.callback'))
        ->assertRedirect('http://frontend.test/login');

    expect(UserProvider::query()->count())->toBe(0);
});
