<?php

namespace App\Http\Requests\Discord;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What the Velo Discord bot sends when someone runs /kanaal in a Discord channel.
 */
class LinkDiscordGuildRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The VerifyDiscordBotToken middleware already checked that this is the bot
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'guild_id' => ['required', 'string', 'max:32'],
            'guild_name' => ['required', 'string', 'max:100'],
            'channel_id' => ['required', 'string', 'max:32'],
            'channel_name' => ['required', 'string', 'max:100'],
            'discord_user_id' => ['required', 'string', 'max:32'],
        ];
    }
}
