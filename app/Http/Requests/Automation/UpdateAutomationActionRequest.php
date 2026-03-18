<?php

namespace App\Http\Requests\Automation;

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
            'action_type' => ['sometimes', Rule::in(['send_email'])],
            'action_config' => ['sometimes', 'array'],
            'action_config.to_email' => ['sometimes', 'email'],
            'action_config.from_email' => ['nullable', 'email'],
            'action_config.subject' => ['nullable', 'string', 'max:255'],
            'template_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('email_templates', 'id')],
            'order_index' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
