<?php

namespace App\Domain\Quotations;

/**
 * The SAP tax code for a quotation line (docs/SPEC.md section 9.5, decision D24).
 *
 * As on HWPL's own quotations: a customer in the same state as Healthware (Telangana)
 * pays CGST + SGST (CSGST5, CSGST18); anywhere else, IGST (IGST5, IGST18). The rate is
 * the item's GST rate.
 *
 * Pure.
 */
final class GstTaxCode
{
    public const RATES = [0, 5, 18];

    /**
     * @return string|null null when the rate is not one HWPL uses, or the customer's state is unknown
     */
    public static function for(?int $rate, ?string $customerState, string $companyState): ?string
    {
        if ($rate === null || ! in_array($rate, self::RATES, true) || $customerState === null || $customerState === '') {
            return null;
        }

        return ($customerState === $companyState ? 'CSGST' : 'IGST').$rate;
    }
}
