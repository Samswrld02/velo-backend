<?php

namespace App\Http\Controllers\Discord;

use App\Enums\SocialProvider;
use App\Http\Controllers\Controller;
use App\Models\UserProvider;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use SocialiteProviders\Discord\Provider as DiscordProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

class DiscordConnectionController extends Controller
{
    public function redirect(): SymfonyRedirectResponse
    {
        /** @var DiscordProvider $driver */
        $driver = Socialite::driver('discord');

        return $driver->setScopes(['identify'])
            ->withConsent()
            ->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $discordUser = Socialite::driver('discord')->user();
        } catch (InvalidStateException|ClientException) {
            return $this->redirectToFrontend('error');
        }

        $isLinkedToOtherUser = UserProvider::query()
            ->where('provider', SocialProvider::Discord)
            ->where('provider_user_id', $discordUser->getId())
            ->where('user_id', '!=', $request->user()->id)
            ->exists();

        if ($isLinkedToOtherUser) {
            return $this->redirectToFrontend('taken');
        }

        $request->user()->providers()->updateOrCreate(
            ['provider' => SocialProvider::Discord],
            [
                'provider_user_id' => $discordUser->getId(),
                'nickname' => $discordUser->getNickname(),
                'avatar' => $discordUser->getAvatar(),
            ],
        );

        return $this->redirectToFrontend('connected');
    }

    // Always 200: "not linked" is a normal answer, not an error
    public function status(Request $request): JsonResponse
    {
        $discordAccount = $request->user()->discordAccount;

        return response()->json([
            'connected' => $discordAccount !== null,
            'nickname' => $discordAccount?->nickname,
        ]);
    }

    private function redirectToFrontend(string $status): RedirectResponse
    {
        return redirect()->away(config('app.frontend_url').'/integrations?discord='.$status);
    }
}
