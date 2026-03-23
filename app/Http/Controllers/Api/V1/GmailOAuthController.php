<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\GmailOAuth\ExchangeGmailOAuthRequest;
use App\Models\Inbox;
use App\Models\OAuthRedirectWhitelist;
use App\Services\GmailService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class GmailOAuthController extends Controller
{
    public function __construct(
        private readonly GmailService $gmailService,
    ) {}

    public function exchange(ExchangeGmailOAuthRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $inbox = Inbox::find($validated['inbox_id']);

        if (! $inbox) {
            throw new ModelNotFoundException;
        }

        $this->ensureOrganizationScope($inbox);
        $this->authorize('update', $inbox);

        if ($inbox->connection_type !== 'gmail') {
            return response()->json([
                'message' => 'Dit postvak is niet van het type Gmail.',
            ], 422);
        }

        $credentials = $inbox->gmail_credentials ?? [];
        $clientId = $credentials['client_id'] ?? config('services.google.client_id');
        $clientSecret = $credentials['client_secret'] ?? config('services.google.client_secret');

        if (empty($clientId) || empty($clientSecret)) {
            return response()->json([
                'message' => 'Gmail client-credentials zijn niet geconfigureerd voor dit postvak.',
            ], 422);
        }

        $credentials = array_merge($credentials, [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]);

        $whitelisted = OAuthRedirectWhitelist::where('uri', $validated['redirect_uri'])
            ->where('is_active', true)
            ->exists();

        if (! $whitelisted) {
            return response()->json([
                'message' => 'Ongeldige redirect URI.',
            ], 403);
        }

        try {
            $tokens = $this->gmailService->exchangeAuthCode(
                $validated['code'],
                $validated['redirect_uri'],
                $credentials,
            );
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => 'Gmail OAuth-uitwisseling mislukt.',
            ], 422);
        }

        $inbox->update([
            'gmail_credentials' => array_merge($credentials, [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'] ?? $credentials['refresh_token'] ?? null,
                'expires_at' => now()->getTimestampMs() + ($tokens['expires_in'] * 1000),
                'connected' => true,
            ]),
        ]);

        return response()->json(['success' => true]);
    }

    private function ensureOrganizationScope(Inbox $inbox): void
    {
        if ($inbox->organization_id !== app('current_organization_id')) {
            throw new ModelNotFoundException;
        }
    }
}
