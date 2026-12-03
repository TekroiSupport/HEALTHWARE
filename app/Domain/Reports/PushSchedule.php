<?php

namespace App\Domain\Reports;

/**
 * When a pushed report is due and which period it covers (docs/SPEC.md section 16). Pure.
 *
 * - daily: every morning, this month so far (yesterday's month on the 1st);
 * - weekly: Monday mornings, this month so far;
 * - monthly: the 1st, the month that just ended.
 */
final class PushSchedule
{
    public const FREQUENCIES = ['daily' => 'Daily', 'weekly' => 'Weekly, on Monday', 'monthly' => 'Monthly, on the 1st'];

    /**
     * @param  string  $today  Y-m-d
     * @param  string|null  $lastSent  Y-m-d of the last push
     */
    public static function due(string $frequency, string $today, ?string $lastSent): bool
    {
        if ($lastSent === $today) {
            return false;
        }

        return match ($frequency) {
            'daily' => true,
            'weekly' => (int) date('N', strtotime($today)) === 1,
            'monthly' => substr($today, 8, 2) === '01',
            default => false,
        };
    }

    /**
     * The month (Y-m) the push covers.
     */
    public static function period(string $frequency, string $today): string
    {
        $previous = date('Y-m', strtotime(substr($today, 0, 8).'01 -1 month'));

        return $frequency === 'monthly' || substr($today, 8, 2) === '01' ? $previous : substr($today, 0, 7);
    }
}
