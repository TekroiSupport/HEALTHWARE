<?php

namespace App\Domain\Posting;

/**
 * What to do after a posting attempt fails (docs/SPEC.md section 6).
 *
 * - Network errors, timeouts, 5xx and expired sessions are retried: 3 attempts in
 *   all, waiting 30 seconds, then 2 minutes.
 * - A business error (4xx with SAP's message, for example a missing item or a
 *   closed period) fails at once: retrying cannot fix the data.
 *
 * Pure.
 */
final class RetryPolicy
{
    public const MAX_ATTEMPTS = 3;

    /** Seconds to wait before attempt 2 and attempt 3. */
    public const BACKOFF = [30, 120];

    /**
     * @param  int|null  $httpStatus  null when SAP could not be reached at all
     * @param  int  $attemptsSoFar  including the one that just failed
     * @return array{retry: bool, delaySeconds: int}
     */
    public static function afterFailure(?int $httpStatus, int $attemptsSoFar): array
    {
        $transient = $httpStatus === null
            || $httpStatus === 401
            || $httpStatus === 408
            || $httpStatus === 429
            || $httpStatus >= 500;

        if (! $transient || $attemptsSoFar >= self::MAX_ATTEMPTS) {
            return ['retry' => false, 'delaySeconds' => 0];
        }

        return ['retry' => true, 'delaySeconds' => self::BACKOFF[$attemptsSoFar - 1] ?? end(self::BACKOFF)];
    }
}
