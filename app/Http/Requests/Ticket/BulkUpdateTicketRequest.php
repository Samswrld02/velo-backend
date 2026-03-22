<?php

namespace App\Http\Requests\Ticket;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkUpdateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ticket_ids' => ['required', 'array', 'min:1', 'max:50'],
            'ticket_ids.*' => [
                'required',
                'uuid',
                Rule::exists('tickets', 'id')
                    ->where('organization_id', app('current_organization_id')),
            ],
            'action' => ['required', 'string', Rule::in([
                'status', 'priority', 'assign', 'unassign', 'add_tags', 'remove_tags',
            ])],
            'status' => ['required_if:action,status', Rule::enum(TicketStatus::class)],
            'priority' => ['required_if:action,priority', Rule::enum(TicketPriority::class)],
            'assignee_id' => [
                'required_if:action,assign',
                'uuid',
                Rule::exists('organization_users', 'user_id')
                    ->where('organization_id', app('current_organization_id')),
            ],
            'tags' => ['required_if:action,add_tags', 'required_if:action,remove_tags', 'array'],
            'tags.*' => ['string', 'max:50'],
        ];
    }
}
