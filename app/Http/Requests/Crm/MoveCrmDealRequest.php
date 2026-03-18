<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MoveCrmDealRequest extends FormRequest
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
            'stage_id' => ['required', 'uuid', Rule::exists('crm_pipeline_stages', 'id')->whereIn('pipeline_id', function ($query) use ($orgId): void {
                $query->select('id')->from('crm_pipelines')->where('organization_id', $orgId);
            })],
        ];
    }
}
