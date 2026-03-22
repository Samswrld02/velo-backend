<?php

namespace App\Http\Requests\Inbox;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInboxRequest extends FormRequest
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
            'email_address' => ['sometimes', 'email', 'max:255', Rule::unique('inboxes', 'email_address')->ignore($this->route('inbox')->id)],
            'reply_from_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'connection_type' => ['sometimes', 'string', Rule::in(['dns', 'gmail'])],
            'gmail_credentials' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'discord_webhook_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'discord_log_webhook_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'sla_policy_id' => [
                'sometimes',
                'nullable',
                Rule::exists('sla_policies', 'id')
                    ->where('organization_id', app('current_organization_id')),
            ],
        ];
    }
}
