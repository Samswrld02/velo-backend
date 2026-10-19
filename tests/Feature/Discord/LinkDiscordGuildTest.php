<?php

use App\Enums\AppRole;
use App\Models\DiscordGuild;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserProvider;
use App\Models\UserRole;

beforeEach(function () {
    config(['services.discord.bot_api_token' => 'secret-bot-token']);

    $this->organization = Organization::factory()->create();
    $this->user = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->organization->id, 'user_id' => $this->user->id]);
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::Admin]);
    $this->provider = UserProvider::factory()->discord()->for($this->user)->create([
        'provider_user_id' => '999999999999999999',
    ]);
});

/**
 * What the bot sends when someone runs /kanaal.
 *
 * @param  array<string, string>  $overrides
 */
function linkGuild(array $overrides = [])
{
    return test()->postJson(route('api.v1.discord.guilds.store'), array_merge([
        'guild_id' => '111111111111111111',
        'guild_name' => 'Velo Team',
        'channel_id' => '222222222222222222',
        'channel_name' => 'velo-meldingen',
        'discord_user_id' => '999999999999999999',
    ], $overrides), ['X-Velo-Bot-Token' => 'secret-bot-token']);
}

test('an admin links a new guild and channel to their organization', function () {
    linkGuild()
        ->assertCreated()
        ->assertJson(['message' => 'Kanaal #velo-meldingen gekoppeld aan Velo ✅']);

    $guild = DiscordGuild::query()->sole();
    expect($guild->organization->is($this->organization))->toBeTrue()
        ->and($guild->guild_id)->toBe('111111111111111111')
        ->and($guild->name)->toBe('Velo Team')
        ->and($guild->channel_id)->toBe('222222222222222222')
        ->and($guild->channel_name)->toBe('velo-meldingen')
        ->and($guild->linkedBy->is($this->provider))->toBeTrue();
});

test('running the command again in another channel updates the channel', function () {
    linkGuild();

    linkGuild(['channel_id' => '333333333333333333', 'channel_name' => 'support'])
        ->assertOk()
        ->assertJson(['message' => 'Kanaal #support gekoppeld aan Velo ✅']);

    expect(DiscordGuild::query()->count())->toBe(1)
        ->and(DiscordGuild::query()->sole()->channel_id)->toBe('333333333333333333');
});

test('a discord user without a linked velo account gets a hint to link it first', function () {
    linkGuild(['discord_user_id' => '000000000000000000'])
        ->assertNotFound()
        ->assertJson(['code' => 'DISCORD_ACCOUNT_NOT_LINKED']);

    expect(DiscordGuild::query()->count())->toBe(0);
});

test('a user who is not an admin cannot link a channel', function () {
    UserRole::query()->where('user_id', $this->user->id)->delete();

    linkGuild()
        ->assertForbidden()
        ->assertJson(['code' => 'ADMIN_REQUIRED']);

    expect(DiscordGuild::query()->count())->toBe(0);
});

test('a user in more than one organization gets an error for now', function () {
    OrganizationUser::create(['organization_id' => Organization::factory()->create()->id, 'user_id' => $this->user->id]);

    linkGuild()
        ->assertConflict()
        ->assertJson(['code' => 'DISCORD_ORGANIZATION_AMBIGUOUS']);

    expect(DiscordGuild::query()->count())->toBe(0);
});

test('a user without an organization gets an error', function () {
    OrganizationUser::query()->where('user_id', $this->user->id)->delete();

    linkGuild()
        ->assertConflict()
        ->assertJson(['code' => 'DISCORD_ORGANIZATION_AMBIGUOUS']);
});

test('a guild linked to another organization is not taken over', function () {
    $other = DiscordGuild::factory()->create(['guild_id' => '111111111111111111']);

    linkGuild()
        ->assertConflict()
        ->assertJson(['code' => 'DISCORD_GUILD_TAKEN']);

    expect($other->fresh()->organization_id)->toBe($other->organization_id);
});

test('all fields are required', function () {
    $this->postJson(route('api.v1.discord.guilds.store'), [], ['X-Velo-Bot-Token' => 'secret-bot-token'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['guild_id', 'guild_name', 'channel_id', 'channel_name', 'discord_user_id']);
});

test('the endpoint is only reachable with the bot token', function () {
    $this->postJson(route('api.v1.discord.guilds.store'))
        ->assertUnauthorized();
});
