<?php

namespace App\Domain\Quotations;

/**
 * Prices of one quotation line (docs/SPEC.md section 9.2). Money in rupees,
 * rounded to the paisa; the discount is a percentage of MRP with up to two decimals.
 *
 * Pure.
 */
final class LinePrice
{
    private function __construct(
        public readonly float $mrp,
        public readonly float $discountPercent,
        public readonly float $quantity,
        public readonly float $discountAmount,   // per unit
        public readonly float $netUnit,
        public readonly float $netTotal,
        public readonly float $mrpTotal,
    ) {}

    public static function of(float $mrp, float $discountPercent, float $quantity): self
    {
        $discountPercent = round(max(0.0, min(100.0, $discountPercent)), 2);
        $netUnit = round($mrp * (1 - $discountPercent / 100), 2);

        return new self(
            mrp: round($mrp, 2),
            discountPercent: $discountPercent,
            quantity: $quantity,
            discountAmount: round($mrp - $netUnit, 2),
            netUnit: $netUnit,
            netTotal: round($netUnit * $quantity, 2),
            mrpTotal: round($mrp * $quantity, 2),
        );
    }

    /**
     * How far below MSP the net price is, as a percentage of MSP; 0 when at or above MSP.
     */
    public function belowMspPercent(?float $msp): float
    {
        if ($msp === null || $msp <= 0 || $this->netUnit >= $msp) {
            return 0.0;
        }

        return round(($msp - $this->netUnit) / $msp * 100, 2);
    }

    /**
     * Gross margin on the net price, as a percentage. Shown to the NSM only (section 3.2).
     */
    public function marginPercent(?float $cost): ?float
    {
        if ($cost === null || $this->netUnit <= 0) {
            return null;
        }

        return round(($this->netUnit - $cost) / $this->netUnit * 100, 1);
    }
}
