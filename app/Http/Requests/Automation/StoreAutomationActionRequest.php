<?php

namespace App\Http\Requests\Automation;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAutomationActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action_type' => ['required', Rule::in(['send_email', 'change_status', 'change_priority'])],
            'action_config' => ['required', 'array'],
            'action_config.to_email' => ['required_if:action_type,send_email', 'email'],
            'action_config.from_email' => ['nullable', 'email'],
            'action_config.subject' => ['nullable', 'string', 'max:255'],
            'action_config.status' => ['required_if:action_type,change_status', Rule::in(array_column(TicketStatus::cases(), 'value'))],
            'action_config.priority' => ['required_if:action_type,change_priority', Rule::in(array_column(TicketPriority::cases(), 'value'))],
            'template_id' => ['nullable', 'uuid', Rule::exists('email_templates', 'id')],
            'order_index' => ['integer', 'min:0'],
        ];
    }
}
