<?php

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the Velo Discord bot may call these routes: it sends a shared secret in X-Velo-Bot-Token.
 */
class VerifyDiscordBotToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.discord.bot_api_token');
        $token = $request->header('X-Velo-Bot-Token');

        if (empty($token)) {
            return response()->json(['message' => 'Missing bot token.', 'code' => ErrorCode::BotTokenMissing->value], 401);
        }

        // Unlike the Postmark webhook there is no "skip in local dev": these routes write data.
        // hash_equals compares in constant time, so the token can't be guessed by timing the response
        if (empty($expected) || ! hash_equals($expected, $token)) {
            return response()->json(['message' => 'Invalid bot token.', 'code' => ErrorCode::BotTokenInvalid->value], 401);
        }

        return $next($request);
    }
}
