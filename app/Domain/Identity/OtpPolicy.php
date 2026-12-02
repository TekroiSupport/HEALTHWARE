<?php

namespace App\Domain\Identity;

/**
 * Rules for the sign-in code sent to the user's mobile (docs/SPEC.md section 3.4).
 *
 * Pure: the caller passes the current time and what was stored.
 */
final class OtpPolicy
{
    public const DIGITS = 6;

    /** A code is valid for 5 minutes. */
    public const VALID_SECONDS = 300;

    /** Wrong entries allowed per code before a new code is needed. */
    public const MAX_ATTEMPTS = 5;

    /** Wait between two codes. */
    public const RESEND_AFTER_SECONDS = 30;

    /** Codes sent to one user in any hour. */
    public const MAX_SENDS_PER_HOUR = 5;

    /**
     * A new code, uniformly random, keeping leading zeros.
     *
     * @param  callable(int, int): int  $random  random_int by default; tests pass their own
     */
    public static function newCode(?callable $random = null): string
    {
        $random ??= random_int(...);

        return str_pad((string) $random(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Whether another code may be sent now, and if not, how many seconds to wait.
     *
     * @param  list<int>  $sentAt  Unix times of codes already sent to this user
     * @return array{allowed: bool, waitSeconds: int}
     */
    public static function canSend(array $sentAt, int $now): array
    {
        rsort($sentAt);
        $last = $sentAt[0] ?? null;

        if ($last !== null && $now - $last < self::RESEND_AFTER_SECONDS) {
            return ['allowed' => false, 'waitSeconds' => self::RESEND_AFTER_SECONDS - ($now - $last)];
        }

        $inLastHour = array_values(array_filter($sentAt, fn (int $t) => $now - $t < 3600));
        if (count($inLastHour) >= self::MAX_SENDS_PER_HOUR) {
            $oldest = min($inLastHour);

            return ['allowed' => false, 'waitSeconds' => 3600 - ($now - $oldest)];
        }

        return ['allowed' => true, 'waitSeconds' => 0];
    }

    /**
     * Check an entered code against the stored one.
     */
    public static function check(
        string $entered,
        string $storedHash,
        int $sentAt,
        int $attempts,
        bool $used,
        int $now,
    ): OtpResult {
        if ($used) {
            return OtpResult::Used;
        }
        if ($attempts >= self::MAX_ATTEMPTS) {
            return OtpResult::TooManyAttempts;
        }
        if ($now - $sentAt >= self::VALID_SECONDS) {
            return OtpResult::Expired;
        }

        $entered = preg_replace('/\s+/', '', $entered) ?? '';
        if (! preg_match('/^\d{'.self::DIGITS.'}$/', $entered) || ! password_verify($entered, $storedHash)) {
            return OtpResult::Wrong;
        }

        return OtpResult::Ok;
    }
}
