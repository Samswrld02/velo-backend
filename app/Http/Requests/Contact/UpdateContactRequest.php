<?php

namespace App\Http\Requests\Contact;

use App\Enums\TicketPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $orgId = app('current_organization_id');
        $contactId = $this->route('contact')->id;

        return [
            'email' => ['sometimes', 'email', Rule::unique('contacts')->where('organization_id', $orgId)->ignore($contactId)],
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'function_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'locale' => ['sometimes', 'nullable', 'string', 'max:10'],
            'external_ref' => ['sometimes', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', 'nullable', Rule::enum(TicketPriority::class)],
            'is_flagged' => ['sometimes', 'boolean'],
            'trello_board_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'trello_board_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'trello_board_url' => ['sometimes', 'nullable', 'url', 'max:500'],
        ];
    }
}
