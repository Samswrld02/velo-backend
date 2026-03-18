<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCrmDealRequest extends FormRequest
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
            'pipeline_id' => ['required', 'uuid', Rule::exists('crm_pipelines', 'id')->where('organization_id', $orgId)],
            'stage_id' => ['required', 'uuid', Rule::exists('crm_pipeline_stages', 'id')->whereIn('pipeline_id', function ($query) use ($orgId): void {
                $query->select('id')->from('crm_pipelines')->where('organization_id', $orgId);
            })],
            'contact_id' => ['nullable', 'uuid', Rule::exists('contacts', 'id')->where('organization_id', $orgId)],
            'owner_id' => ['nullable', 'uuid', 'exists:users,id'],
            'title' => ['required', 'string', 'max:255'],
            'value' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'max:3'],
            'expected_close_date' => ['nullable', 'date'],
            'probability' => ['nullable', 'integer', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string'],
            'rotting_days' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
