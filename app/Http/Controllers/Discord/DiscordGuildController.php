<?php

namespace App\Http\Controllers\Discord;

use App\Enums\ErrorCode;
use App\Enums\SocialProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Discord\LinkDiscordGuildRequest;
use App\Http\Resources\DiscordGuildResource;
use App\Models\DiscordGuild;
use App\Models\UserProvider;
use Illuminate\Http\JsonResponse;

/**
 * store() is called by the Velo Discord bot. The bot shows `message` to the user as-is,
 * so every response (also errors) carries a Dutch message.
 */
class DiscordGuildController extends Controller
{
    // For the frontend: the servers linked to the current organization
    public function index(): JsonResponse
    {
        $guilds = DiscordGuild::query()
            ->where('organization_id', app('current_organization_id'))
            ->orderBy('name')
            ->get();

        return DiscordGuildResource::collection($guilds)->response();
    }

    public function store(LinkDiscordGuildRequest $request): JsonResponse
    {
        $provider = UserProvider::query()
            ->where('provider', SocialProvider::Discord)
            ->where('provider_user_id', $request->validated('discord_user_id'))
            ->first();
        $user = $provider?->user;

        if ($user === null) {
            return $this->error('Koppel eerst je Discord-account in Velo via Integraties.', ErrorCode::DiscordAccountNotLinked, 404);
        }

        if (! $user->isAdmin()) {
            return $this->error('Alleen beheerders kunnen een kanaal koppelen.', ErrorCode::AdminRequired, 403);
        }

        // For now we only know which organization to use when the user is in exactly one
        $organizations = $user->organizations;

        if ($organizations->isEmpty()) {
            return $this->error('Je account zit nog in geen enkele organisatie.', ErrorCode::DiscordOrganizationAmbiguous, 409);
        }

        if ($organizations->count() > 1) {
            return $this->error('Je zit in meerdere organisaties; koppelen via Discord kan dan nog niet.', ErrorCode::DiscordOrganizationAmbiguous, 409);
        }

        $organization = $organizations->first();

        $existing = DiscordGuild::query()->where('guild_id', $request->validated('guild_id'))->first();

        if ($existing !== null && $existing->organization_id !== $organization->id) {
            return $this->error('Deze Discord-server is al aan een andere organisatie gekoppeld.', ErrorCode::DiscordGuildTaken, 409);
        }

        $guild = DiscordGuild::query()->updateOrCreate(
            ['guild_id' => $request->validated('guild_id')],
            [
                'organization_id' => $organization->id,
                'name' => $request->validated('guild_name'),
                'channel_id' => $request->validated('channel_id'),
                'channel_name' => $request->validated('channel_name'),
                'linked_by_provider_id' => $provider->id,
            ],
        );

        return response()->json(
            ['message' => "Kanaal #{$guild->channel_name} gekoppeld aan Velo ✅"],
            $guild->wasRecentlyCreated ? 201 : 200,
        );
    }

    private function error(string $message, ErrorCode $code, int $status): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code->value], $status);
    }
}
