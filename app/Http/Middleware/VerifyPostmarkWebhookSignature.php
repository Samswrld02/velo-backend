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

        $signature = $request->header('X-Postmark-Signature');

        if (empty($signature)) {
            return response()->json(['message' => 'Missing webhook signature.'], 401);
        }

        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $token, true));

        if (! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        return $next($request);
    }
}
