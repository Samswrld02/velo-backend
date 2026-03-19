<?php

namespace App\Services;

use App\Models\EmailBlockPattern;
use Illuminate\Support\Facades\Log;

class EmailBlockPatternService
{
    /**
     * Check if an inbound email should be blocked based on the organization's active block patterns.
     */
    public function isBlocked(string $organizationId, string $fromEmail, string $subject, string $body): bool
    {
        $patterns = EmailBlockPattern::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get();

        if ($patterns->isEmpty()) {
            return false;
        }

        return $patterns->contains(fn (EmailBlockPattern $pattern): bool => $this->matches($pattern, $fromEmail, $subject, $body));
    }

    /**
     * Check if a single block pattern matches the given email content.
     */
    public function matches(EmailBlockPattern $pattern, string $fromEmail, string $subject, string $body): bool
    {
        $textToCheck = mb_strtolower($fromEmail."\n".$subject."\n".strip_tags($body));
        $lowerPattern = mb_strtolower($pattern->pattern);

        return match ($pattern->match_type) {
            'contains' => str_contains($textToCheck, $lowerPattern),
            'starts_with' => str_starts_with($textToCheck, $lowerPattern),
            'exact' => $textToCheck === $lowerPattern,
            'regex' => $this->safeRegexMatch($pattern->pattern, $fromEmail."\n".$subject."\n".$body),
            default => false,
        };
    }

    private function safeRegexMatch(string $patternString, string $subject): bool
    {
        $result = @preg_match('/'.str_replace('/', '\/', $patternString).'/i', $subject);

        if ($result === false || preg_last_error() !== PREG_NO_ERROR) {
            Log::warning('EmailBlockPattern regex execution error', [
                'pattern' => $patternString,
                'error_code' => preg_last_error(),
            ]);

            return false;
        }

        return (bool) $result;
    }
}
