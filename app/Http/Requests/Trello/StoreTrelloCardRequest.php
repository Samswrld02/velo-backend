<?php

namespace App\Http\Requests\Trello;

use Illuminate\Foundation\Http\FormRequest;

class StoreTrelloCardRequest extends FormRequest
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
            'list_id' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:500'],
            'description' => ['sometimes', 'nullable', 'string', 'max:16000'],
        ];
    }
}
