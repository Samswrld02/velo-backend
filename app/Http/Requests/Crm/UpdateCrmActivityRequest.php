<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCrmActivityRequest extends FormRequest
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
            'activity_type' => ['sometimes', 'string', Rule::in(['task', 'call', 'meeting', 'follow_up', 'email'])],
            'title' => ['sometimes', 'string', 'max:255'],
            'deal_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('crm_deals', 'id')->where('organization_id', $orgId)],
            'contact_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('contacts', 'id')->where('organization_id', $orgId)],
            'assigned_to' => ['sometimes', 'nullable', 'uuid', 'exists:users,id'],
            'description' => ['sometimes', 'nullable', 'string'],
            'priority' => ['sometimes', 'string', Rule::in(['low', 'normal', 'high'])],
            'is_completed' => ['sometimes', 'boolean'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'completed_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
