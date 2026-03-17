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
            'preferences' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
