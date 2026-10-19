<?php

use App\Models\User;
use App\Models\UserProvider;

beforeEach(function () {
    $this->user = User::factory()->create();
});

test('a user with a linked discord account gets connected true and the nickname', function () {
    UserProvider::factory()->discord()->for($this->user)->create(['nickname' => 'sam']);

    $this->actingAs($this->user, 'sanctum')
        ->getJson(route('api.v1.discord.status'))
        ->assertOk()
        ->assertExactJson(['connected' => true, 'nickname' => 'sam']);
});

test('a user without a linked discord account gets connected false', function () {
    $this->actingAs($this->user, 'sanctum')
        ->getJson(route('api.v1.discord.status'))
        ->assertOk()
        ->assertExactJson(['connected' => false, 'nickname' => null]);
});

test('a discord account of another user does not count as connected', function () {
    UserProvider::factory()->discord()->create();

    $this->actingAs($this->user, 'sanctum')
        ->getJson(route('api.v1.discord.status'))
        ->assertOk()
        ->assertJson(['connected' => false]);
});

test('a guest cannot check the discord status', function () {
    $this->getJson(route('api.v1.discord.status'))
        ->assertUnauthorized();
});
