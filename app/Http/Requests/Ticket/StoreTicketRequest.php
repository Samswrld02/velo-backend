<?php

namespace App\Http\Requests\Ticket;

use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'inbox_id' => ['required', 'uuid', Rule::exists('inboxes', 'id')],
            'requester_id' => ['required', 'uuid', Rule::exists('contacts', 'id')],
            'subject' => ['required', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'priority' => ['nullable', Rule::enum(TicketPriority::class)],
            'type' => ['nullable', Rule::enum(TicketType::class)],
            'channel' => ['nullable', Rule::enum(TicketChannel::class)],
            'category' => ['nullable', 'string', 'max:100'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'custom_fields' => ['nullable', 'array'],
        ];
    }
}
