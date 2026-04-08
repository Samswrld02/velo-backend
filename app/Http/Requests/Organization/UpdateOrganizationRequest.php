<?php

namespace App\Http\Requests\Organization;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOrganizationRequest extends FormRequest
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
            'external_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'email_address' => ['sometimes', 'nullable', 'email', 'max:255'],
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'brand_colors' => ['sometimes', 'nullable', 'array'],
            'brand_colors.primary' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand_colors.secondary' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'discord_critical_role_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'default_email_template_id' => ['sometimes', 'nullable', 'uuid'],
            'trello_api_token' => ['sometimes', 'nullable', 'string'],
            'signature_template' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }
}
