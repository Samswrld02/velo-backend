<?php

namespace App\Http\Requests\Contact;

use App\Enums\TicketPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreContactRequest extends FormRequest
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
            'email' => ['required', 'email', Rule::unique('contacts')->where('organization_id', $orgId)],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'function_title' => ['nullable', 'string', 'max:255'],
            'locale' => ['nullable', 'string', 'max:10'],
            'external_ref' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', Rule::enum(TicketPriority::class)],
            'is_flagged' => ['nullable', 'boolean'],
            'trello_board_id' => ['nullable', 'string', 'max:255'],
            'trello_board_name' => ['nullable', 'string', 'max:255'],
            'trello_board_url' => ['nullable', 'url', 'max:500'],
        ];
    }
}
