<?php

namespace App\Http\Requests\Automation;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAutomationActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action_type' => ['sometimes', Rule::in(['send_email', 'change_status', 'change_priority'])],
            'action_config' => ['sometimes', 'array'],
            'action_config.to_email' => ['sometimes', 'email'],
            'action_config.from_email' => ['nullable', 'email'],
            'action_config.subject' => ['nullable', 'string', 'max:255'],
            'action_config.status' => ['sometimes', Rule::in(array_column(TicketStatus::cases(), 'value'))],
            'action_config.priority' => ['sometimes', Rule::in(array_column(TicketPriority::cases(), 'value'))],
            'template_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('email_templates', 'id')],
            'order_index' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
