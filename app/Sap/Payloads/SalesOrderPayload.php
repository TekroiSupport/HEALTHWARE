<?php

namespace App\Sap\Payloads;

use App\Models\OrderRequest;
use App\Models\QuoteLine;

/**
 * An order request as a SAP Sales Order (ORDR), copied from the posted Proforma Invoice
 * (docs/SPEC.md section 13, step 4), as HWPL copies most orders from quotations today.
 *
 * - Every line refers to its line on the PI's SAP quotation (BaseType 23, BaseEntry,
 *   BaseLine), so SAP copies item, quantity, price, discount, tax code and warehouse:
 *   prices cannot drift from what was approved.
 * - Lines approved below MSP carry the approval id the SAP-side check looks for.
 * - The customer's PO number and date go in the customer reference and document date.
 * - The queue adds U_CRMUUID.
 */
final class SalesOrderPayload
{
    /** SAP's object type of a sales quotation. */
    public const QUOTATION = 23;

    /**
     * @param  int  $piDocEntry  the PI's quotation in SAP
     * @param  int|null  $approvalId  the PI's final approval, for lines below MSP
     * @return array<string, mixed>
     */
    public static function from(OrderRequest $r, string $cardCode, int $piDocEntry, ?int $approvalId, ?int $salesPerson, string $today): array
    {
        $r->loadMissing('proforma.lines');
        $pi = $r->proforma;

        return array_filter([
            'CardCode' => $cardCode,
            'DocDate' => $today,
            'DocDueDate' => $r->deliver_by->toDateString(),
            'TaxDate' => $r->po_date->toDateString(),
            'NumAtCard' => mb_substr($r->po_number, 0, 100),
            'SalesPersonCode' => $salesPerson,
            'Comments' => mb_substr("Customer PO {$r->po_number} · copied from Proforma Invoice {$pi->quote_no} v{$pi->version}", 0, 254),
            'U_CRMOPP' => (string) $r->opportunity_id,
            'DocumentLines' => $pi->lines->values()->map(fn (QuoteLine $l, int $i) => array_filter([
                'BaseType' => self::QUOTATION,
                'BaseEntry' => $piDocEntry,
                'BaseLine' => $i,
                'U_APPROVALID' => (float) $l->below_msp_percent > 0 && $approvalId !== null ? (string) $approvalId : null,
            ], fn ($v) => $v !== null))->all(),
        ], fn ($v) => $v !== null);
    }
}
