<?php

use App\Http\Middleware\VerifyDiscordBotToken;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    // A test-only route, so the middleware is tested on its own
    Route::middleware(VerifyDiscordBotToken::class)->post('/_test/discord-bot', fn () => response()->json(['ok' => true]));

    config(['services.discord.bot_api_token' => 'secret-bot-token']);
});

test('a request with the correct bot token is let through', function () {
    $this->postJson('/_test/discord-bot', [], ['X-Velo-Bot-Token' => 'secret-bot-token'])
        ->assertOk();
});

test('a request without a bot token is rejected', function () {
    $this->postJson('/_test/discord-bot')
        ->assertUnauthorized()
        ->assertJson(['code' => 'BOT_TOKEN_MISSING']);
});

test('a request with a wrong bot token is rejected', function () {
    $this->postJson('/_test/discord-bot', [], ['X-Velo-Bot-Token' => 'wrong'])
        ->assertUnauthorized()
        ->assertJson(['code' => 'BOT_TOKEN_INVALID']);
});

test('every request is rejected when no bot token is configured', function () {
    config(['services.discord.bot_api_token' => null]);

    $this->postJson('/_test/discord-bot', [], ['X-Velo-Bot-Token' => ''])
        ->assertUnauthorized();
});
