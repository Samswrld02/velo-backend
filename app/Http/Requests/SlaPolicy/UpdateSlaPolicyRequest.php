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
        ];
    }
}
