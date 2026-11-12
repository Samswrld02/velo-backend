<?php

use App\Enums\AppRole;
use App\Models\DiscordGuild;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\User;
use App\Models\UserRole;

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->user = User::factory()->create();
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
});

test('a member sees the discord guilds linked to their organization', function () {
    $guild = DiscordGuild::factory()->for($this->org)->create([
        'guild_id' => '111111111111111111',
        'name' => 'Velo Team',
        'channel_id' => '222222222222222222',
        'channel_name' => 'velo-meldingen',
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->getJson(route('api.v1.discord.guilds.index'), $this->headers)
        ->assertOk()
        ->assertExactJson([[
            'id' => $guild->id,
            'guild_id' => '111111111111111111',
            'name' => 'Velo Team',
            'channel_id' => '222222222222222222',
            'channel_name' => 'velo-meldingen',
            'updated_at' => $guild->updated_at->toISOString(),
        ]]);
});

test('guilds of another organization are not shown', function () {
    DiscordGuild::factory()->create();

    $this->actingAs($this->user, 'sanctum')
        ->getJson(route('api.v1.discord.guilds.index'), $this->headers)
        ->assertOk()
        ->assertExactJson([]);
});

test('a guest cannot list discord guilds', function () {
    $this->getJson(route('api.v1.discord.guilds.index'), $this->headers)
        ->assertUnauthorized();
});
