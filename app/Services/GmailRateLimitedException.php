<?php

namespace App\Services;

use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Gmail answered with a 429: the inbox must not be called again before $retryAfter.
 */
final class GmailRateLimitedException extends RuntimeException
{
    public function __construct(public readonly CarbonInterface $retryAfter, string $message = '')
    {
        parent::__construct($message ?: "Gmail rate limit bereikt, opnieuw proberen na {$retryAfter->toIso8601String()}");
    }
}
