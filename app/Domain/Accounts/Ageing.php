<?php

namespace App\Domain\Accounts;

use DateTimeImmutable;

/**
 * Receivables ageing for Account 360 (docs/SPEC.md sections 8.1, 16 R24): open invoice
 * balances by how far past their due date they are.
 *
 * Pure. Dates are Y-m-d.
 */
final class Ageing
{
    public const BUCKETS = ['Not due', '1–30 days', '31–60 days', '61–90 days', 'Over 90 days'];

    public static function daysOverdue(string $due, string $today): int
    {
        return max(0, (int) (new DateTimeImmutable($due))->diff(new DateTimeImmutable($today))->format('%r%a'));
    }

    public static function bucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => self::BUCKETS[0],
            $daysOverdue <= 30 => self::BUCKETS[1],
            $daysOverdue <= 60 => self::BUCKETS[2],
            $daysOverdue <= 90 => self::BUCKETS[3],
            default => self::BUCKETS[4],
        };
    }

    /**
     * @param  list<array{due: string, balance: float}>  $invoices
     * @return array{buckets: array<string, float>, total: float, overdue: float, oldestDays: int}
     */
    public static function summary(array $invoices, string $today, float $unappliedCredits = 0.0): array
    {
        $buckets = array_fill_keys(self::BUCKETS, 0.0);
        $oldest = 0;
        foreach ($invoices as $i) {
            $days = self::daysOverdue($i['due'], $today);
            $buckets[self::bucket($days)] += $i['balance'];
            $oldest = max($oldest, $days);
        }
        $buckets = array_map(fn ($v) => round($v, 2), $buckets);
        $total = round(array_sum($buckets) - $unappliedCredits, 2);

        return [
            'buckets' => $buckets,
            'total' => $total,
            'overdue' => round(array_sum($buckets) - $buckets[self::BUCKETS[0]], 2),
            'oldestDays' => $oldest,
        ];
    }
}
