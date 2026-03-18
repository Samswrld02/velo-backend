<?php

namespace App\Http\Requests\Automation;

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
            'action_type' => ['required', Rule::in(['send_email'])],
            'action_config' => ['required', 'array'],
            'action_config.to_email' => ['required_if:action_type,send_email', 'nullable', 'email'],
            'action_config.from_email' => ['nullable', 'email'],
            'action_config.subject' => ['nullable', 'string', 'max:255'],
            'template_id' => ['nullable', 'uuid', Rule::exists('email_templates', 'id')],
            'order_index' => ['integer', 'min:0'],
        ];
    }
}
