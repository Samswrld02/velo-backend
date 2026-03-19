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

            $delimitedPattern = '/'.str_replace('/', '\/', $value).'/i';

            if (@preg_match($delimitedPattern, '') === false) {
                $fail('Het opgegeven regex-patroon is ongeldig.');

                return;
            }

            $this->detectReDoS($delimitedPattern, $fail);
        };
    }

    private function detectReDoS(string $delimitedPattern, \Closure $fail): void
    {
        $originalLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000');

        try {
            // Anchor the pattern to force full-string matching; unanchored patterns
            // can partially match adversarial input without triggering backtracking.
            $patternBody = substr($delimitedPattern, 1, strrpos($delimitedPattern, '/') - 1);
            $anchoredPattern = '/^(?:'.$patternBody.')$/i';

            $adversarialInputs = [
                str_repeat('a', 50).'!',
                str_repeat('a ', 25).'!',
            ];

            foreach ($adversarialInputs as $input) {
                preg_match($anchoredPattern, $input);

                if (preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR) {
                    $fail('Het opgegeven regex-patroon kan prestatieproblemen veroorzaken en is niet toegestaan.');

                    return;
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $originalLimit);
        }
    }
}
