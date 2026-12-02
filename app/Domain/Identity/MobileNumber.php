<?php

namespace App\Domain\Identity;

/**
 * Indian mobile numbers: ten digits starting 6 to 9, stored as +91XXXXXXXXXX.
 */
final class MobileNumber
{
    /**
     * Accepts "98480 12345", "+91 98480-12345", "091 9848012345", "919848012345".
     * Returns +91 and ten digits, or null when it is not an Indian mobile number.
     */
    public static function normalise(?string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $input) ?? '';

        if (strlen($digits) === 13 && str_starts_with($digits, '091')) {
            $digits = substr($digits, 3);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? '+91'.$digits : null;
    }

    /**
     * For screens: "+91 98480 12345".
     */
    public static function display(?string $normalised): ?string
    {
        return $normalised === null ? null : substr($normalised, 0, 3).' '.substr($normalised, 3, 5).' '.substr($normalised, 8);
    }

    /**
     * For screens: "+91 ••••• ••345". Shows enough to recognise the number, not enough to use it.
     */
    public static function masked(string $normalised): string
    {
        return '+91 ••••• ••'.substr($normalised, -3);
    }
}
