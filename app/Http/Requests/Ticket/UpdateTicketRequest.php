<?php

namespace App\Http\Requests\Ticket;

use App\Enums\TicketChannel;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'inbox_id' => ['sometimes', 'uuid', Rule::exists('inboxes', 'id')],
            'requester_id' => ['sometimes', 'uuid', Rule::exists('contacts', 'id')],
            'subject' => ['sometimes', 'string', 'max:500'],
            'description' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', Rule::enum(TicketStatus::class)],
            'priority' => ['sometimes', Rule::enum(TicketPriority::class)],
            'type' => ['sometimes', Rule::enum(TicketType::class)],
            'channel' => ['sometimes', Rule::enum(TicketChannel::class)],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tags' => ['sometimes', 'nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'custom_fields' => ['sometimes', 'nullable', 'array'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'sla_deadline' => ['sometimes', 'nullable', 'date'],
            // assignee_id is managed via TicketAssigneeController (BE-11), not through ticket update
        ];
    }
}
