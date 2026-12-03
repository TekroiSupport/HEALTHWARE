<?php

namespace App\Domain\Quotations;

use App\Domain\Identity\Role;

/**
 * A principal's discount bands (docs/SPEC.md section 4.3, decision D6): ascending limits, each
 * with who approves a discount up to it; the last band may have no upper limit.
 *
 * Pure.
 */
final class DiscountBands
{
    /**
     * Who may approve a band: the Sales Exec applies it (none), the RM or Sales Support, the
     * approvers ApprovalRoute routes a discount to. The NSM comes in through MSP, not bands.
     */
    public const APPROVERS = [null, Role::Rm, Role::Support];

    /**
     * @param  list<array{upTo: float|null, approver: Role|null}>  $bands
     * @return list<string>
     */
    public static function problems(array $bands): array
    {
        if ($bands === []) {
            return ['Give at least one band.'];
        }
        $out = [];
        $last = 0.0;
        foreach ($bands as $i => $b) {
            $n = $i + 1;
            $isLast = $i === count($bands) - 1;
            if ($b['upTo'] === null && ! $isLast) {
                $out[] = "Band {$n}: only the last band may have no upper limit.";
            } elseif ($b['upTo'] !== null && ($b['upTo'] <= $last || $b['upTo'] > 100)) {
                $out[] = "Band {$n}: limits go up, each above the one before, up to 100%.";
            }
            if (! in_array($b['approver'], self::APPROVERS, true)) {
                $out[] = "Band {$n}: choose who approves.";
            }
            $last = $b['upTo'] ?? $last;
        }

        return $out;
    }

    /**
     * "up to 15% → Sales Exec; up to 30% → Regional Manager; above → Sales Support".
     *
     * @param  list<array{upTo: float|null, approver: Role|null}>  $bands
     */
    public static function describe(array $bands): string
    {
        if ($bands === []) {
            return 'no bands: discounted quotations are blocked';
        }

        return implode('; ', array_map(fn ($b) => ($b['upTo'] === null ? 'above' : 'up to '.rtrim(rtrim(number_format($b['upTo'], 2), '0'), '.').'%')
            .' → '.($b['approver']?->label() ?? 'Sales Exec'), $bands));
    }
}
