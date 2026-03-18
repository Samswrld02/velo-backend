<?php

namespace App\Http\Requests\CronJob;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCronJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['sometimes', 'boolean'],
            'interval_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
        ];
    }
}
