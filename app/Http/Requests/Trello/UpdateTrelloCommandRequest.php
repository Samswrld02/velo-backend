<?php

namespace App\Http\Requests\Trello;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTrelloCommandRequest extends FormRequest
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
            'trigger_pattern' => ['sometimes', 'string', 'max:255'],
            'action_type' => ['sometimes', 'string', 'in:create_card,add_to_list', 'max:50'],
            'trello_list_id' => ['sometimes', 'string', 'max:255'],
            'trello_list_name' => ['sometimes', 'string', 'max:255'],
            'card_title_template' => ['sometimes', 'nullable', 'string', 'max:500'],
            'card_description_template' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
