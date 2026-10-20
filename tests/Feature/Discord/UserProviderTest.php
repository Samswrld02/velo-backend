<?php

use App\Enums\SocialProvider;
use App\Models\User;
use App\Models\UserProvider;
use Illuminate\Database\UniqueConstraintViolationException;

test('a user can have a linked discord account', function () {
    $user = User::factory()->create();
    $provider = UserProvider::factory()->discord()->for($user)->create([
        'provider_user_id' => '123456789012345678',
    ]);

    expect($user->providers)->toHaveCount(1)
        ->and($user->discordAccount->is($provider))->toBeTrue()
        ->and($user->discordAccount->provider)->toBe(SocialProvider::Discord)
        ->and($user->discordAccount->provider_user_id)->toBe('123456789012345678')
        ->and($provider->user->is($user))->toBeTrue();
});

test('discordAccount is null when the user has not linked discord', function () {
    $user = User::factory()->create();

    expect($user->discordAccount)->toBeNull();
});

test('a discord account can only be linked to one user', function () {
    UserProvider::factory()->discord()->create(['provider_user_id' => '123']);

    UserProvider::factory()->discord()->create(['provider_user_id' => '123']);
})->throws(UniqueConstraintViolationException::class);

test('a user can only link one discord account', function () {
    $user = User::factory()->create();
    UserProvider::factory()->discord()->for($user)->create();

    UserProvider::factory()->discord()->for($user)->create();
})->throws(UniqueConstraintViolationException::class);

test('provider links are removed when the user is force deleted', function () {
    $user = User::factory()->create();
    UserProvider::factory()->discord()->for($user)->create();

    $user->forceDelete();

    expect(UserProvider::query()->count())->toBe(0);
});
