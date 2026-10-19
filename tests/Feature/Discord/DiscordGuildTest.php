<?php

use App\Models\DiscordGuild;
use App\Models\Organization;
use App\Models\UserProvider;
use Illuminate\Database\UniqueConstraintViolationException;

test('a discord guild belongs to an organization and remembers who linked it', function () {
    $organization = Organization::factory()->create();
    $provider = UserProvider::factory()->discord()->create();

    $guild = DiscordGuild::factory()->for($organization)->create([
        'guild_id' => '111111111111111111',
        'channel_id' => '222222222222222222',
        'linked_by_provider_id' => $provider->id,
    ]);

    expect($guild->organization->is($organization))->toBeTrue()
        ->and($guild->linkedBy->is($provider))->toBeTrue()
        ->and($guild->guild_id)->toBe('111111111111111111')
        ->and($guild->channel_id)->toBe('222222222222222222')
        ->and($organization->discordGuilds)->toHaveCount(1);
});

test('a discord guild can only be linked once', function () {
    DiscordGuild::factory()->create(['guild_id' => '123']);

    DiscordGuild::factory()->create(['guild_id' => '123']);
})->throws(UniqueConstraintViolationException::class);

test('guilds are removed when the organization is deleted', function () {
    $guild = DiscordGuild::factory()->create();

    $guild->organization->delete();

    expect(DiscordGuild::query()->count())->toBe(0);
});

test('a guild stays linked when the person who linked it unlinks their discord account', function () {
    $provider = UserProvider::factory()->discord()->create();
    $guild = DiscordGuild::factory()->create(['linked_by_provider_id' => $provider->id]);

    $provider->delete();

    expect($guild->fresh())->not->toBeNull()
        ->and($guild->fresh()->linked_by_provider_id)->toBeNull();
});
