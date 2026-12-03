<?php

namespace App\Domain\Targets;

use DateTimeImmutable;

/**
 * Target periods on HWPL's financial year, April to March (docs/SPEC.md section 15):
 * a month "2026-12", a quarter "2026-Q3" (Oct–Dec of FY 2026-27) or a year "FY2026".
 *
 * Pure.
 */
final class Period
{
    /**
     * The months a period covers, Y-m, in order; null when the period is not valid.
     *
     * @return list<string>|null
     */
    public static function months(string $period): ?array
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period)) {
            return [$period];
        }
        if (preg_match('/^FY(\d{4})$/', $period, $m)) {
            return self::run((int) $m[1], 0, 12);
        }
        if (preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) {
            return self::run((int) $m[1], 3 * ((int) $m[2] - 1), 3);
        }

        return null;
    }

    /**
     * The financial year a month falls in: April 2026 to March 2027 is FY2026.
     */
    public static function fiscalYear(string $month): int
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return $m >= 4 ? $y : $y - 1;
    }

    public static function quarterOf(string $month): string
    {
        $m = (int) substr($month, 5, 2);
        $q = intdiv((($m + 8) % 12), 3) + 1;   // Apr–Jun 1, Jul–Sep 2, Oct–Dec 3, Jan–Mar 4

        return self::fiscalYear($month).'-Q'.$q;
    }

    public static function label(string $period): string
    {
        if (preg_match('/^FY(\d{4})$/', $period, $m)) {
            return 'FY '.$m[1].'–'.substr((string) ($m[1] + 1), -2);
        }
        if (preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) {
            $months = self::months($period);

            return 'Q'.$m[2].' '.self::short($months[0]).' – '.self::short($months[2]);
        }

        return (new DateTimeImmutable($period.'-01'))->format('M Y');
    }

    /**
     * First and last day of a period, Y-m-d.
     *
     * @return array{0: string, 1: string}
     */
    public static function dates(string $period): array
    {
        $months = self::months($period) ?? [$period];

        return [$months[0].'-01', (new DateTimeImmutable(end($months).'-01'))->format('Y-m-t')];
    }

    /**
     * Months from 1 April of the financial year, counted forward: no month arithmetic by hand.
     *
     * @return list<string>
     */
    private static function run(int $fy, int $fromApril, int $count): array
    {
        $april = new DateTimeImmutable("{$fy}-04-01");

        return array_map(fn ($i) => $april->modify('+'.($fromApril + $i).' months')->format('Y-m'), range(0, $count - 1));
    }

    private static function short(string $month): string
    {
        return (new DateTimeImmutable($month.'-01'))->format('M Y');
    }
}
