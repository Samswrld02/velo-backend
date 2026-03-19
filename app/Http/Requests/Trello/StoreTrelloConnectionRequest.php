<?php

namespace App\Http\Requests\Trello;

use Illuminate\Foundation\Http\FormRequest;

class StoreTrelloConnectionRequest extends FormRequest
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
            'board_id' => ['required', 'string', 'max:255'],
            'board_name' => ['required', 'string', 'max:255'],
            'board_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'card_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'card_url' => ['sometimes', 'nullable', 'string', 'url', 'max:500'],
        ];
    }
}
