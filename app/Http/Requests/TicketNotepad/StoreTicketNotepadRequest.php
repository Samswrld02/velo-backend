<?php

namespace App\Http\Requests\TicketNotepad;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTicketNotepadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'entry_type' => ['required', Rule::in(['text', 'code', 'file', 'image'])],
            'content' => ['required_if:entry_type,text', 'required_if:entry_type,code', 'nullable', 'string'],
            'language' => [
                'required_if:entry_type,code',
                'nullable',
                Rule::in(['javascript', 'typescript', 'python', 'html', 'css', 'json', 'sql', 'bash', 'plaintext']),
            ],
            'file' => array_filter([
                'required_if:entry_type,file',
                'required_if:entry_type,image',
                'file',
                'max:10240',
                $this->input('entry_type') === 'image' ? 'mimes:jpg,jpeg,png,gif,webp,svg' : null,
            ]),
        ];
    }
}
