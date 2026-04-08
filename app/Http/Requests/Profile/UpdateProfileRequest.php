<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email_signature' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'function_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'organization_email_signature' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'preferences' => ['sometimes', 'nullable', 'array'],
            'preferences.notifications' => ['sometimes', 'array'],
            'preferences.notifications.ticket_assigned' => ['sometimes', 'boolean'],
            'preferences.notifications.sla_warning' => ['sometimes', 'boolean'],
            'preferences.notifications.new_ticket' => ['sometimes', 'boolean'],
            'preferences.notifications.ticket_reply' => ['sometimes', 'boolean'],
            'preferences.notifications.ticket_closed' => ['sometimes', 'boolean'],
            'preferences.nudge_v1_dismissed' => ['sometimes', 'boolean'],
        ];
    }
}
