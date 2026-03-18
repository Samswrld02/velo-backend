<?php

namespace App\Http\Requests\Discord;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDiscordHookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'discord_webhook_url' => ['sometimes', 'nullable', 'string', 'url', 'max:500'],
            'discord_log_webhook_url' => ['sometimes', 'nullable', 'string', 'url', 'max:500'],
        ];
    }
}
