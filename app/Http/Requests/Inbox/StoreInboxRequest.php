<?php

namespace App\Http\Requests\Inbox;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInboxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email_address' => ['required', 'email', 'max:255', Rule::unique('inboxes', 'email_address')],
            'reply_from_email' => ['nullable', 'email', 'max:255'],
            'connection_type' => ['required', 'string', Rule::in(['dns', 'gmail'])],
            'gmail_credentials' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
            'discord_webhook_url' => ['nullable', 'url', 'max:1000'],
            'discord_log_webhook_url' => ['nullable', 'url', 'max:1000'],
            'sla_policy_id' => [
                'nullable',
                Rule::exists('sla_policies', 'id')
                    ->where('organization_id', app('current_organization_id')),
            ],
        ];
    }
}
