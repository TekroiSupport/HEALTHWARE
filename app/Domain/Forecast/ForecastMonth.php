<?php

namespace App\Domain\Forecast;

use DateTimeImmutable;

/**
 * Which document puts an opportunity in the forecast, and for which month
 * (docs/SPEC.md section 10, gate 3 of section 21):
 *
 * - a live Proforma Invoice → this month
 * - else the latest live Discounted Quote → next month
 * - else a live Budgetary Quote only → the month after next
 * - else not in the forecast
 *
 * "Live" is approved, issued or accepted, and not past its validity. Only the latest live
 * version of the chosen category counts; superseded, expired, rejected and draft ones do not.
 *
 * Pure. Dates are Y-m-d; months are Y-m.
 */
final class ForecastMonth
{
    public const LIVE = ['APPROVED', 'ISSUED', 'ACCEPTED'];

    /** category => months ahead, most advanced first */
    private const AHEAD = ['PI' => 0, 'DQ' => 1, 'BQ' => 2];

    /**
     * @param  iterable<array{id: int, category: string, status: string, version: int, valid_until?: string|null}>  $documents
     * @return array{document: int, category: string, month: string}|null
     */
    public static function for(iterable $documents, string $today): ?array
    {
        $best = [];
        foreach ($documents as $d) {
            if (! isset(self::AHEAD[$d['category']]) || ! in_array($d['status'], self::LIVE, true)) {
                continue;
            }
            if (($d['valid_until'] ?? null) !== null && $d['valid_until'] < $today) {
                continue;
            }
            $current = $best[$d['category']] ?? null;
            if ($current === null || $d['version'] > $current['version'] || ($d['version'] === $current['version'] && $d['id'] > $current['id'])) {
                $best[$d['category']] = $d;
            }
        }

        foreach (self::AHEAD as $category => $ahead) {
            if (isset($best[$category])) {
                return [
                    'document' => $best[$category]['id'],
                    'category' => $category,
                    'month' => self::add(substr($today, 0, 7), $ahead),
                ];
            }
        }

        return null;
    }

    /**
     * A month plus some months, across year ends: add('2026-12', 2) is '2027-02'.
     */
    public static function add(string $month, int $months): string
    {
        return (new DateTimeImmutable($month.'-01'))->modify("+{$months} months")->format('Y-m');
    }

    public static function label(string $month): string
    {
        return (new DateTimeImmutable($month.'-01'))->format('M Y');
    }
}
