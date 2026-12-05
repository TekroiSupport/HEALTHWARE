<?php

namespace App\Domain\Posting;

/**
 * Nightly reconciliation (docs/SPEC.md sections 6 and 21, Gate 2): every document the CRM posted
 * must be in SAP under the same number, not cancelled, with the same net total; nothing may sit
 * in the queue for long; and SAP must hold no CRM document the CRM does not know.
 *
 * Pure.
 */
final class Reconciliation
{
    public const MISSING = 'missing';

    public const OTHER_NUMBER = 'other_number';

    public const CANCELLED = 'cancelled';

    public const TOTAL = 'total';

    public const FAILED = 'failed';

    public const STUCK = 'stuck';

    public const UNKNOWN = 'unknown';

    public const LABELS = [
        self::MISSING => 'Posted, but not found in SAP',
        self::OTHER_NUMBER => 'In SAP under a different number',
        self::CANCELLED => 'Cancelled in SAP',
        self::TOTAL => 'Total differs from SAP',
        self::FAILED => 'Posting failed',
        self::STUCK => 'Waiting to post for too long',
        self::UNKNOWN => 'In SAP, not known to the CRM',
    ];

    /** Rupees of difference allowed between the CRM's and SAP's net totals (rounding). */
    public const TOLERANCE = 1.0;

    /**
     * A posted document against what SAP holds under its CRM id.
     *
     * @param  array{key: string, cancelled: bool, total: ?float}|null  $sap
     */
    public static function posted(string $sapKey, ?float $crmTotal, ?array $sap): ?string
    {
        return match (true) {
            $sap === null => self::MISSING,
            $sap['key'] !== $sapKey => self::OTHER_NUMBER,
            $sap['cancelled'] => self::CANCELLED,
            $crmTotal !== null && $sap['total'] !== null && abs($crmTotal - $sap['total']) > self::TOLERANCE => self::TOTAL,
            default => null,
        };
    }

    /**
     * A queue entry not yet posted: failed, or pending (or being posted) longer than the limit.
     */
    public static function unposted(string $status, int $minutesWaiting, int $limitMinutes): ?string
    {
        return match (true) {
            $status === 'failed' => self::FAILED,
            in_array($status, ['pending', 'posting'], true) && $minutesWaiting >= $limitMinutes => self::STUCK,
            default => null,
        };
    }

    /**
     * CRM ids found in SAP that the CRM's queue does not hold.
     *
     * @param  list<string>  $inSap
     * @param  list<string>  $known
     * @return list<string>
     */
    public static function unknown(array $inSap, array $known): array
    {
        return array_values(array_diff(array_unique($inSap), $known));
    }

    /**
     * One line for the run: "All 128 postings match SAP" or "3 differences in 128 postings".
     *
     * @param  array<string, int>  $counts  code => number
     */
    public static function summary(int $checked, array $counts): string
    {
        $total = array_sum($counts);
        if ($total === 0) {
            return $checked === 1 ? 'The posting checked matches SAP.' : "All {$checked} postings checked match SAP.";
        }
        $parts = [];
        foreach (self::LABELS as $code => $label) {
            if (($counts[$code] ?? 0) > 0) {
                $parts[] = "{$counts[$code]} ".lcfirst($label);
            }
        }

        return ($total === 1 ? '1 difference' : "{$total} differences")." in {$checked} ".($checked === 1 ? 'posting' : 'postings').': '.implode('; ', $parts).'.';
    }
}
