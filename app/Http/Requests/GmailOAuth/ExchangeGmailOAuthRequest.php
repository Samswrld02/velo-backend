<?php

namespace App\Http\Requests\GmailOAuth;

use Illuminate\Foundation\Http\FormRequest;

class ExchangeGmailOAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:1000'],
            'inbox_id' => ['required', 'uuid'],
            'redirect_uri' => ['required', 'url', 'max:500'],
        ];
    }
}
