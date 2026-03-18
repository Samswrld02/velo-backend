<?php

namespace App\Http\Requests\EmailBlockPattern;

use Illuminate\Foundation\Http\FormRequest;

class UpdateEmailBlockPatternRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'pattern' => ['sometimes', 'string', 'max:500', $this->regexValidationRule()],
            'match_type' => ['sometimes', 'string', 'in:contains,starts_with,exact,regex'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function regexValidationRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $matchType = $this->input('match_type', $this->route('email_block_pattern')->match_type);

            if ($matchType !== 'regex') {
                return;
            }

            if (@preg_match('/'.str_replace('/', '\/', $value).'/i', '') === false) {
                $fail('Het opgegeven regex-patroon is ongeldig.');
            }
        };
    }
}
