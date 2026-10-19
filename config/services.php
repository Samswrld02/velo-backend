<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
        'webhook_token' => env('POSTMARK_WEBHOOK_TOKEN'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'trello' => [
        'key' => env('TRELLO_API_KEY'),
    ],

    'claude_code' => [
        'ssh_host' => env('CLAUDE_SSH_HOST'),
        'ssh_port' => env('CLAUDE_SSH_PORT', '22'),
        'ssh_user' => env('CLAUDE_SSH_USER'),
        'ssh_key_path' => env('CLAUDE_SSH_KEY_PATH'),
        'ssh_known_hosts_path' => env('CLAUDE_SSH_KNOWN_HOSTS_PATH'),
        'timeout' => env('CLAUDE_SSH_TIMEOUT', 60),
    ],

    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect' => env('DISCORD_REDIRECT_URL'),
        // Shared secret the Velo Discord bot sends in X-Velo-Bot-Token
        'bot_api_token' => env('DISCORD_BOT_API_TOKEN'),
    ],

];
