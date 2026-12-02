<?php

namespace App\Domain\Quotations;

use App\Domain\Identity\Role;

/**
 * Who must approve a quotation version before it is issued (docs/SPEC.md sections 4.3, 9.3, 9.4).
 *
 * 1. Each line's discount falls in a band of the principal's policy; the highest
 *    band across lines sets the discount approver (none, RM or Sales Support).
 * 2. Any line below MSP needs the RM, who sees MSP.
 * 3. A line further below MSP than the RM may approve alone (decision D4) also needs the NSM, who sees GM.
 *
 * Steps run in order RM → Sales Support → NSM; the last step is the final approver.
 * A principal without bands cannot have a discounted line routed, so the version is blocked.
 *
 * Pure.
 */
final class ApprovalRoute
{
    /**
     * @param  list<array{discountPercent: float, belowMspPercent: float}>  $lines
     * @param  list<array{upTo: float|null, approver: Role|null}>  $bands  ascending; upTo null = no upper limit
     * @return array{steps: list<Role>, blocked: string|null, discountApprover: Role|null, mspLines: list<int>, beyondRmLimit: list<int>}
     */
    public static function for(array $lines, array $bands, float $rmMspLimitPercent): array
    {
        $anyDiscount = array_filter($lines, fn ($l) => $l['discountPercent'] > 0) !== [];

        if ($anyDiscount && $bands === []) {
            return [
                'steps' => [],
                'blocked' => 'Discount bands for this principal are not set up yet. Sales Support must load them before a discounted quotation can go out.',
                'discountApprover' => null,
                'mspLines' => [],
                'beyondRmLimit' => [],
            ];
        }

        $rank = fn (?Role $r) => match ($r) {
            null => 0, Role::Rm => 1, Role::Support => 2, default => 3
        };
        $discountApprover = null;
        $mspLines = [];
        $beyond = [];

        foreach ($lines as $i => $line) {
            $approver = self::bandApprover($line['discountPercent'], $bands);
            if ($rank($approver) > $rank($discountApprover)) {
                $discountApprover = $approver;
            }
            if ($line['belowMspPercent'] > 0) {
                $mspLines[] = $i;
                if ($line['belowMspPercent'] > $rmMspLimitPercent) {
                    $beyond[] = $i;
                }
            }
        }

        $steps = [];
        if ($discountApprover === Role::Rm || $mspLines !== []) {
            $steps[] = Role::Rm;
        }
        if ($discountApprover === Role::Support) {
            $steps[] = Role::Support;
        }
        if ($beyond !== []) {
            $steps[] = Role::Nsm;
        }

        return ['steps' => $steps, 'blocked' => null, 'discountApprover' => $discountApprover, 'mspLines' => $mspLines, 'beyondRmLimit' => $beyond];
    }

    /**
     * @param  list<array{upTo: float|null, approver: Role|null}>  $bands
     */
    public static function bandApprover(float $discountPercent, array $bands): ?Role
    {
        if ($discountPercent <= 0) {
            return null;
        }
        foreach ($bands as $band) {
            if ($band['upTo'] === null || $discountPercent <= $band['upTo']) {
                return $band['approver'];
            }
        }

        return end($bands)['approver'] ?? null; // above the last limit: the top band's approver
    }

    /**
     * As the prototype writes it: "RM → NSM · Final: NSM", or "No approval needed".
     *
     * @param  list<Role>  $steps
     */
    public static function describe(array $steps): string
    {
        if ($steps === []) {
            return 'No approval needed';
        }
        $short = fn (Role $r) => match ($r) {
            Role::Rm => 'RM', Role::Nsm => 'NSM', Role::Support => 'Sales Support', default => $r->label()
        };
        $names = array_map($short, $steps);

        return implode(' → ', $names).' · Final: '.end($names);
    }
}
