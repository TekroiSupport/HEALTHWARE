<?php

namespace App\Domain\Dealers;

use App\Domain\Identity\Role;

/**
 * Dealer orders (docs/SPEC.md section 12): who approves, what a line may be, and where an order stands. Pure.
 *
 *   PENDING      waiting for approval
 *   RETURNED     sent back for correction; the person who raised it edits and resubmits
 *   REJECTED     refused
 *   CREDIT_HOLD  approved, but the dealer has invoices overdue too long: Finance releases or rejects
 *   QUEUED       the sales order is on its way to SAP (Ordered once SAP returns its number)
 */
final class DealerOrderRules
{
    public const PENDING = 'PENDING';

    public const RETURNED = 'RETURNED';

    public const REJECTED = 'REJECTED';

    public const CREDIT_HOLD = 'CREDIT_HOLD';

    public const QUEUED = 'QUEUED';

    public const ORDERED = 'ORDERED';

    /**
     * Who approves: the RM over the person who raised it; the NSM when a line is below MSP
     * or when an RM or the NSM raised it (nobody approves their own order).
     *
     * @param  list<array{price: float, msp: float|null}>  $lines
     */
    public static function approver(array $lines, Role $raisedBy): Role
    {
        $belowMsp = array_filter($lines, fn ($l) => $l['msp'] !== null && $l['price'] < $l['msp']) !== [];

        return $belowMsp || in_array($raisedBy, [Role::Rm, Role::Nsm], true) ? Role::Nsm : Role::Rm;
    }

    /**
     * @param  bool  $managesOwner  the user is the RM over the person who raised it
     */
    public static function mayDecide(Role $role, Role $approver, bool $managesOwner, bool $raisedIt): bool
    {
        if ($raisedIt) {
            return false;
        }

        return $role === Role::Nsm || ($approver === Role::Rm && $role === Role::Rm && $managesOwner);
    }

    /**
     * Problems with the lines, as sentences keyed by line index.
     *
     * @param  list<array{quantity: float, price: float, mrp: float, endUserPrice: float|null}>  $lines
     * @return array<int, string>
     */
    public static function lineProblems(array $lines): array
    {
        $out = [];
        foreach ($lines as $i => $l) {
            $out[$i] = match (true) {
                $l['quantity'] <= 0 || floor($l['quantity']) != $l['quantity'] => 'Quantity must be a whole number above 0.',
                $l['price'] <= 0 => 'Set the dealer price.',
                $l['mrp'] > 0 && $l['price'] > $l['mrp'] => 'The dealer price is above MRP.',
                $l['endUserPrice'] !== null && $l['endUserPrice'] < $l['price'] => 'The end-user price is below the dealer price.',
                default => null,
            };
        }

        return array_filter($out, fn ($p) => $p !== null);
    }

    public static function editable(string $status): bool
    {
        return $status === self::RETURNED;
    }

    /**
     * End-user POs can be linked to any order not rejected: before approval, so the sales
     * order carries the end-user references (section 12), and after, for a dealer's stock order.
     */
    public static function linkable(string $status): bool
    {
        return in_array($status, [self::PENDING, self::RETURNED, self::CREDIT_HOLD, self::QUEUED], true);
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::PENDING => 'Waiting for approval',
            self::RETURNED => 'Returned for correction',
            self::REJECTED => 'Rejected',
            self::CREDIT_HOLD => 'On credit hold',
            self::QUEUED => 'Not yet posted',
            self::ORDERED => 'Ordered',
            default => $status,
        };
    }
}
