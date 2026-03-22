<?php

namespace App\Http\Requests\TicketEditorSnapshot;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTicketEditorSnapshotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['required', 'string'], // base64-encoded Yjs state
        ];
    }
}
