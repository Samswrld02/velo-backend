<?php

namespace App\Http\Requests\SlaPolicy;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSlaPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'response_time_hours' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'resolution_time_hours' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'priority_overrides' => ['sometimes', 'nullable', 'array'],
            'priority_overrides.*' => ['array'],
            'priority_overrides.*.response_time_hours' => ['nullable', 'integer', 'min:1'],
            'priority_overrides.*.resolution_time_hours' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
            'business_hours_start' => ['sometimes', 'nullable', 'string', 'regex:/^\d{2}:\d{2}$/', 'required_with:business_hours_end,working_days'],
            'business_hours_end' => ['sometimes', 'nullable', 'string', 'regex:/^\d{2}:\d{2}$/', 'required_with:business_hours_start', function (string $attribute, mixed $value, \Closure $fail) {
                $start = $this->input('business_hours_start');
                if ($start !== null && $value !== null && $value <= $start) {
                    $fail('Het einde van de werktijden moet na het begin liggen.');
                }
            }],
            'working_days' => ['sometimes', 'nullable', 'array', 'required_with:business_hours_start'],
            'working_days.*' => ['integer', 'between:1,7'],
        ];
    }
}
