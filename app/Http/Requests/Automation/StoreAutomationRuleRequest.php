<?php

namespace App\Http\Requests\Automation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAutomationRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $orgId = app('current_organization_id');

        return [
            'inbox_id' => [
                'required',
                'uuid',
                Rule::exists('inboxes', 'id')->where('organization_id', $orgId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'event_type' => [
                'required',
                Rule::in(['ticket_created', 'message_added', 'ticket_closed', 'priority_changed', 'ticket_on_hold', 'ticket_waiting_for_customer']),
            ],
            'is_active' => ['boolean'],
            'conditions' => ['nullable', 'array'],
        ];
    }
}
