<?php

namespace App\Http\Requests\TicketMessage;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
            'visibility' => ['required', Rule::enum(MessageVisibility::class)],
            'author_type' => ['required', Rule::in([MessageAuthorType::Agent->value, MessageAuthorType::System->value])],
            'in_reply_to_message_id' => ['nullable', 'uuid', Rule::exists('ticket_messages', 'id')],
        ];
    }
}
