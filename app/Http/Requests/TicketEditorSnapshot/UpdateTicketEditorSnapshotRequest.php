<?php

namespace App\Http\Requests\TicketEditorSnapshot;

use Illuminate\Foundation\Http\FormRequest;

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
            'state' => ['required', 'string', 'max:65535'], // base64-encoded Yjs state
        ];
    }
}
