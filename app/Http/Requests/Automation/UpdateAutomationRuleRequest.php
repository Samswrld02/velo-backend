<?php

namespace App\Http\Requests\Automation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAutomationRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'event_type' => [
                'sometimes',
                Rule::in(['ticket_created', 'message_added', 'ticket_closed', 'priority_changed', 'ticket_on_hold', 'ticket_waiting_for_customer']),
            ],
            'is_active' => ['sometimes', 'boolean'],
            'conditions' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
