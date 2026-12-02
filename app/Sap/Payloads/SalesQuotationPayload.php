<?php

namespace App\Sap\Payloads;

use App\Domain\Quotations\GstTaxCode;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;

/**
 * An issued quotation version as a SAP Sales Quotation (OQUT) (docs/SPEC.md sections 6, 9.5, 19).
 *
 * - Lines carry MRP as the unit price with the line discount, so SAP's net matches the CRM's.
 * - MSP is frozen on the line (U_MSP). Lines approved below MSP carry the approval id
 *   (U_APPROVALID) that the order check in SAP looks for.
 * - As on HWPL's own quotations, every line has its GST tax code (IGST or CGST + SGST
 *   by the customer's state, at the item's rate) and a warehouse.
 * - The header has the owner's sales employee.
 * - The queue adds U_CRMUUID.
 */
final class SalesQuotationPayload
{
    /**
     * Items on the version with no GST rate: the version cannot be issued until Sales Support sets them.
     *
     * @param  array<string, int|null>  $rates  item code => GST rate
     * @return list<string>
     */
    public static function itemsWithoutRate(QuoteVersion $v, array $rates): array
    {
        return $v->lines->pluck('item_code')->unique()->filter(fn ($code) => ! in_array($rates[$code] ?? null, GstTaxCode::RATES, true))->values()->all();
    }

    /**
     * @param  string|null  $cardCode  the account's SAP code, or null to take it from the business partner job it waits for
     * @param  array{state: string, companyState: string, rates: array<string, int|null>, warehouse: string, salesPerson: int|null}  $context
     * @return array<string, mixed>
     */
    public static function from(QuoteVersion $v, ?string $cardCode, ?int $approvalId, array $context): array
    {
        $v->loadMissing('lines', 'opportunity');

        return array_filter([
            'CardCode' => $cardCode ?? '{{parent.CardCode}}',
            'DocDate' => $v->issued_at->toDateString(),
            'DocDueDate' => $v->valid_until->toDateString(),
            'NumAtCard' => "{$v->quote_no} v{$v->version}",
            'SalesPersonCode' => $context['salesPerson'],
            'Comments' => mb_substr(trim("{$v->categoryLabel()} · {$v->opportunity->title}".($v->remarks ? " · {$v->remarks}" : '')), 0, 254),
            'U_CRMOPP' => (string) $v->opportunity_id,
            'U_CRMVER' => $v->version,
            'U_QCAT' => $v->category->value,
            'U_APPROVALID' => $approvalId === null ? null : (string) $approvalId,
            'DocumentLines' => $v->lines->values()->map(fn (QuoteLine $l) => array_filter([
                'ItemCode' => $l->item_code,
                'Quantity' => (float) $l->quantity,
                'UnitPrice' => (float) $l->mrp,
                'DiscountPercent' => (float) $l->discount_percent,
                'TaxCode' => GstTaxCode::for($context['rates'][$l->item_code] ?? null, $context['state'], $context['companyState']),
                'WarehouseCode' => $context['warehouse'],
                'U_MSP' => $l->msp === null ? null : (float) $l->msp,
                'U_APPROVALID' => (float) $l->below_msp_percent > 0 && $approvalId !== null ? (string) $approvalId : null,
            ], fn ($v) => $v !== null))->all(),
        ], fn ($v) => $v !== null);
    }
}
