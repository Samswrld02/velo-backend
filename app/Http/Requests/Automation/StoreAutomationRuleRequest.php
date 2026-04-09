<?php

namespace App\Http\Requests\Automation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
                'required_without:schedule_type',
                'nullable',
                Rule::in(['ticket_created', 'message_added', 'ticket_closed', 'priority_changed', 'ticket_on_hold', 'ticket_waiting_for_customer']),
            ],
            'schedule_type' => [
                'required_without:event_type',
                'nullable',
                Rule::in(['inactivity', 'open_age']),
            ],
            'schedule_value' => ['required_with:schedule_type', 'nullable', 'integer', 'min:1', 'max:8760'],
            'is_active' => ['boolean'],
            'conditions' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $hasEvent = ! empty($this->input('event_type'));
            $hasSchedule = ! empty($this->input('schedule_type'));

            if ($hasEvent && $hasSchedule) {
                $validator->errors()->add('event_type', 'Een regel kan niet zowel een event_type als een schedule_type hebben.');
            }
        });
    }
}
