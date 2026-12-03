<?php

namespace App\Domain\Clinical;

/**
 * The Clinical Apps engineer's desk (docs/SPEC.md section 23.7; prototype "My clinical desk"):
 * skills by principal, training at customer sites and when a refresher is due, the visits owed
 * after an installation, and how much an installed system is used against what was expected.
 *
 * Pure.
 */
final class ClinicalRules
{
    /** Skill levels, lowest first (prototype: Basic, Trained, Expert, Certified). */
    public const LEVELS = ['BASIC' => 'Basic', 'TRAINED' => 'Trained', 'EXPERT' => 'Expert', 'CERTIFIED' => 'Certified'];

    /** Below this share of the expected cases a site is flagged (prototype: < 60%). */
    public const LOW_UTILISATION = 60;

    /**
     * Where a training stands: scheduled, completed, or a refresher due once N months have passed.
     */
    public static function trainingStatus(string $status, string $date, int $refresherMonths, string $today): string
    {
        if ($status === 'SCHEDULED') {
            return $date < $today ? 'Overdue' : 'Scheduled';
        }
        $refresher = date('Y-m-d', strtotime("{$date} +{$refresherMonths} months"));

        return $refresher <= $today ? 'Refresher due' : 'Completed';
    }

    /**
     * Post-installation visits: one owed at each of $days after installation (prototype: 30-day and
     * 90-day checks). Visits made after installation count in order: the first meets the first
     * check, and so on.
     *
     * @param  list<string>  $visits  Y-m-d of visits made after installation
     * @param  list<int>  $days  e.g. [30, 90, 180]
     * @return array{done: int, owed: int, next: string|null, overdue: bool, daysLate: int}
     */
    public static function postInstall(string $installedOn, array $visits, string $today, array $days): array
    {
        sort($days);
        $made = count(array_filter($visits, fn ($v) => $v >= $installedOn));
        $done = min($made, count($days));
        $next = $done < count($days) ? date('Y-m-d', strtotime("{$installedOn} +{$days[$done]} days")) : null;
        $late = $next !== null && $next < $today ? (int) round((strtotime($today) - strtotime($next)) / 86400) : 0;

        return ['done' => $done, 'owed' => count($days), 'next' => $next, 'overdue' => $late > 0, 'daysLate' => $late];
    }

    /**
     * Cases a month against what the site expected: percent, and whether it is low.
     *
     * @return array{percent: float|null, low: bool}
     */
    public static function utilisation(?int $actual, ?int $expected): array
    {
        if ($actual === null || $expected === null || $expected <= 0) {
            return ['percent' => null, 'low' => false];
        }
        $pct = round(100 * $actual / $expected, 1);

        return ['percent' => $pct, 'low' => $pct < self::LOW_UTILISATION];
    }
}
