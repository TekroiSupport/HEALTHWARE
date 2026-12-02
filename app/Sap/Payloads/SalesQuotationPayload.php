<?php

namespace App\Sap\Payloads;

use App\Models\QuoteLine;
use App\Models\QuoteVersion;

/**
 * An issued quotation version as a SAP Sales Quotation (OQUT) (docs/SPEC.md sections 6, 9.5, 19).
 *
 * Lines carry MRP as the unit price with the line discount, so SAP's net matches the CRM's.
 * MSP is frozen on the line (U_MSP); lines approved below MSP carry the approval id
 * (U_APPROVALID) that the order check in SAP looks for. U_CRMUUID is added by the queue.
 * Tax codes are left to SAP's defaults for the item and business partner.
 */
final class SalesQuotationPayload
{
    /**
     * @param  string|null  $cardCode  the account's SAP code, or null to take it from the business partner job it waits for
     * @return array<string, mixed>
     */
    public static function from(QuoteVersion $v, ?string $cardCode, ?int $approvalId): array
    {
        $v->loadMissing('lines', 'opportunity');

        return array_filter([
            'CardCode' => $cardCode ?? '{{parent.CardCode}}',
            'DocDate' => $v->issued_at->toDateString(),
            'DocDueDate' => $v->valid_until->toDateString(),
            'NumAtCard' => "{$v->quote_no} v{$v->version}",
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
                'U_MSP' => $l->msp === null ? null : (float) $l->msp,
                'U_APPROVALID' => (float) $l->below_msp_percent > 0 && $approvalId !== null ? (string) $approvalId : null,
            ], fn ($v) => $v !== null))->all(),
        ], fn ($v) => $v !== null);
    }
}
