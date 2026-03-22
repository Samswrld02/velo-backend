<?php

namespace App\Http\Requests\Discord;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDiscordLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $orgId = app('current_organization_id');

        return [
            'inbox_id' => ['required', 'uuid', Rule::exists('inboxes', 'id')->where('organization_id', $orgId)],
            'ticket_id' => ['required', 'uuid', Rule::exists('tickets', 'id')->where('organization_id', $orgId)],
            'ticket_number' => ['required', 'integer'],
            'ticket_subject' => ['required', 'string', 'max:500'],
            'event_type' => ['required', 'string', Rule::in([
                'ticket_created',
                'status_changed',
                'priority_changed',
                'assignee_added',
                'assignee_removed',
                'tag_added',
                'tag_removed',
                'reply_sent',
                'contact_changed',
                'trello_board_connected',
                'trello_board_disconnected',
                'trello_card_created',
            ])],
            'actor_name' => ['required', 'string', 'max:255'],
            'actor_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('users', 'id')],
            'details' => ['sometimes', 'array'],
        ];
    }
}
