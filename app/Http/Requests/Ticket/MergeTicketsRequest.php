<?php

namespace App\Http\Requests\Ticket;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MergeTicketsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'source_ticket_ids' => ['required', 'array', 'min:1', 'max:10'],
            'source_ticket_ids.*' => [
                'uuid',
                Rule::exists('tickets', 'id')
                    ->where('organization_id', app('current_organization_id')),
            ],
            'target_ticket_id' => [
                'required',
                'uuid',
                Rule::exists('tickets', 'id')
                    ->where('organization_id', app('current_organization_id')),
                Rule::notIn($this->input('source_ticket_ids', [])),
            ],
        ];
    }
}
