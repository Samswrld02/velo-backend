<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyPostmarkWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('services.postmark.webhook_token');

        // Skip verification when no token is configured (local dev)
        if (empty($token)) {
            return $next($request);
        }

        $signature = $request->header('X-Postmark-Webhook-Token');

        if (empty($signature)) {
            return response()->json(['message' => 'Missing webhook signature.'], 401);
        }

        if (! hash_equals($token, $signature)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        return $next($request);
    }
}
