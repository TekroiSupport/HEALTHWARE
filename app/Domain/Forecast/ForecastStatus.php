<?php

namespace App\Domain\Forecast;

use App\Domain\Identity\Role;

/**
 * The status the Sales Exec gives each forecast line, and what it counts for
 * (docs/SPEC.md section 10): Commit = Expected + Likely; Best case = Commit + Not expected;
 * Deferred and Cancelled are left out.
 *
 * Pure.
 */
final class ForecastStatus
{
    public const EXPECTED = 'EXPECTED';

    public const LIKELY = 'LIKELY';

    public const NOT_EXPECTED = 'NOT_EXPECTED';

    public const DEFERRED = 'DEFERRED';

    public const CANCELLED = 'CANCELLED';

    public const ALL = [self::EXPECTED, self::LIKELY, self::NOT_EXPECTED, self::DEFERRED, self::CANCELLED];

    public static function inCommit(?string $status): bool
    {
        return in_array($status, [self::EXPECTED, self::LIKELY], true);
    }

    public static function inBestCase(?string $status): bool
    {
        return self::inCommit($status) || $status === self::NOT_EXPECTED;
    }

    /**
     * Totals of a set of lines.
     *
     * @param  iterable<array{status: string|null, value: float, quantity?: float}>  $lines
     * @return array{byStatus: array<string, float>, none: float, commit: float, bestCase: float, commitQty: float, bestCaseQty: float}
     */
    public static function totals(iterable $lines): array
    {
        $by = array_fill_keys(self::ALL, 0.0);
        $none = $commit = $best = $commitQty = $bestQty = 0.0;
        foreach ($lines as $l) {
            $status = $l['status'];
            if ($status === null || ! isset($by[$status])) {
                $none += $l['value'];
            } else {
                $by[$status] += $l['value'];
            }
            if (self::inCommit($status)) {
                $commit += $l['value'];
                $commitQty += $l['quantity'] ?? 0;
            }
            if (self::inBestCase($status)) {
                $best += $l['value'];
                $bestQty += $l['quantity'] ?? 0;
            }
        }

        return [
            'byStatus' => array_map(fn ($v) => round($v, 2), $by),
            'none' => round($none, 2),
            'commit' => round($commit, 2),
            'bestCase' => round($best, 2),
            'commitQty' => $commitQty,
            'bestCaseQty' => $bestQty,
        ];
    }

    /**
     * Who may set a line's status: the opportunity's owner sets it; their RM or the NSM may
     * override it, with a reason that is logged. Returns 'set', 'override' or null.
     */
    public static function access(Role $role, bool $isOwner, bool $ownerInScope): ?string
    {
        if (! $role->maySell()) {
            return null;
        }
        if ($isOwner) {
            return 'set';
        }

        return in_array($role, [Role::Rm, Role::Nsm], true) && $ownerInScope ? 'override' : null;
    }

    /**
     * Quantity Purchase should order from the principal: the committed quantity less what is
     * free in stock and what is already on open principal purchase orders. Never below 0.
     *
     * Free stock can be negative (sales orders committed beyond what is on hand, as in HWPL's
     * SAP); that shortfall is demand too, and an open purchase order may already cover it, so
     * it is not clamped to 0.
     */
    public static function toOrder(float $commitQty, float $available, float $onOrder): float
    {
        return max(0.0, $commitQty - $available - max(0.0, $onOrder));
    }
}
