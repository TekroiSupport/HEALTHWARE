<?php

namespace App\Domain\Dealers;

/**
 * Linking end-user PO lines to dealer order lines (docs/SPEC.md section 12, test gate 9). Pure.
 *
 * One dealer order can serve many end-user POs and one end-user PO can be served by several
 * dealer orders, but the quantity linked to a dealer order line can never exceed its
 * quantity, nor the quantity of the end-user PO line.
 */
final class DealerLinks
{
    /**
     * Why the link cannot be made, or null.
     *
     * @param  array{item: string, quantity: float, linked: float, status: string, dealer: string}  $orderLine  linked: already linked to any end-user PO
     * @param  array{item: string, quantity: float, linked: float, dealer: string}  $poLine  linked: already linked to any dealer order
     */
    public static function problem(float $quantity, array $orderLine, array $poLine): ?string
    {
        return match (true) {
            $quantity <= 0 || floor($quantity) != $quantity => 'Link a whole quantity above 0.',
            $orderLine['dealer'] !== $poLine['dealer'] => 'This order is for another dealer.',
            ! DealerOrderRules::linkable($orderLine['status']) => 'A rejected dealer order cannot be linked.',
            $orderLine['item'] !== $poLine['item'] => 'The items differ.',
            $orderLine['quantity'] < $orderLine['linked'] + $quantity => sprintf('Only %s left on the dealer order line.', self::qty($orderLine['quantity'] - $orderLine['linked'])),
            $poLine['quantity'] < $poLine['linked'] + $quantity => sprintf('Only %s of the end-user PO line is still unlinked.', self::qty($poLine['quantity'] - $poLine['linked'])),
            default => null,
        };
    }

    public static function remaining(float $quantity, float $linked): float
    {
        return max(0.0, $quantity - $linked);
    }

    private static function qty(float $q): string
    {
        return rtrim(rtrim(number_format(max(0.0, $q), 2, '.', ''), '0'), '.');
    }
}
