<?php

namespace App\Http\Requests\Automation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
                'nullable',
                Rule::in(['ticket_created', 'message_added', 'ticket_closed', 'priority_changed', 'ticket_on_hold', 'ticket_waiting_for_customer']),
            ],
            'schedule_type' => [
                'sometimes',
                'nullable',
                Rule::in(['inactivity', 'open_age']),
            ],
            'schedule_value' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:8760'],
            'is_active' => ['sometimes', 'boolean'],
            'conditions' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $hasEvent = $this->has('event_type') && ! empty($this->input('event_type'));
            $hasSchedule = $this->has('schedule_type') && ! empty($this->input('schedule_type'));

            if ($hasEvent && $hasSchedule) {
                $validator->errors()->add('event_type', 'Een regel kan niet zowel een event_type als een schedule_type hebben.');
            }
        });
    }
}
