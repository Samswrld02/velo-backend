<?php

namespace App\Http\Requests\Trello;

use Illuminate\Foundation\Http\FormRequest;

class StoreTrelloCommandRequest extends FormRequest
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
            'contact_id' => ['required', 'string', 'uuid'],
            'trigger_pattern' => ['required', 'string', 'max:255'],
            'action_type' => ['sometimes', 'string', 'in:create_card,add_to_list', 'max:50'],
            'trello_list_id' => ['required', 'string', 'max:255'],
            'trello_list_name' => ['required', 'string', 'max:255'],
            'card_title_template' => ['sometimes', 'nullable', 'string', 'max:500'],
            'card_description_template' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
