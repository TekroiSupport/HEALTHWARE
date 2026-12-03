<?php

namespace App\Sap\Payloads;

use App\Domain\Quotations\GstTaxCode;
use App\Models\DealerOrder;
use App\Models\DealerOrderLine;

/**
 * An approved dealer order as a SAP Sales Order (ORDR) to the dealer (docs/SPEC.md section 12).
 *
 * - Customer: the dealer's SAP code. The dealer's PO number and date go in the customer
 *   reference and document date, and in U_DEALERPO.
 * - End-user references: U_ENDUSERPO (the linked end-user PO numbers) and U_ENDUSER (the end
 *   user's SAP code, when the end user has one).
 * - Lines at the dealer price, with the GST tax code by the dealer's state and the item's
 *   rate, the sales warehouse, and the approval id on lines below MSP.
 * - The queue adds U_CRMUUID.
 */
final class DealerSalesOrderPayload
{
    /**
     * @param  array{dealerState: string|null, companyState: string, rates: array<string, int|null>, warehouse: string, salesPerson: int|null, approvalId: int|null, endUser: string|null, endUserPos: string|null}  $context
     * @return array<string, mixed>
     */
    public static function from(DealerOrder $o, array $context, string $today): array
    {
        $o->loadMissing('lines');

        return array_filter([
            'CardCode' => $o->dealer_card_code,
            'DocDate' => $today,
            'DocDueDate' => $o->deliver_by->toDateString(),
            'TaxDate' => $o->po_date->toDateString(),
            'NumAtCard' => mb_substr($o->po_number, 0, 100),
            'SalesPersonCode' => $context['salesPerson'],
            'Comments' => mb_substr("Dealer order {$o->reference()} · dealer PO {$o->po_number}", 0, 254),
            'U_CRMOPP' => $o->opportunity_id === null ? null : (string) $o->opportunity_id,
            'U_DEALERPO' => mb_substr($o->po_number, 0, 50),
            'U_ENDUSERPO' => $context['endUserPos'] === null ? null : mb_substr($context['endUserPos'], 0, 100),
            'U_ENDUSER' => $context['endUser'],
            'DocumentLines' => $o->lines->values()->map(fn (DealerOrderLine $l) => array_filter([
                'ItemCode' => $l->item_code,
                'Quantity' => (float) $l->quantity,
                'UnitPrice' => (float) $l->unit_price,
                'TaxCode' => GstTaxCode::for($context['rates'][$l->item_code] ?? null, $context['dealerState'], $context['companyState']),
                'WarehouseCode' => $context['warehouse'],
                'U_APPROVALID' => $l->msp !== null && (float) $l->unit_price < (float) $l->msp && $context['approvalId'] !== null ? (string) $context['approvalId'] : null,
            ], fn ($v) => $v !== null))->all(),
        ], fn ($v) => $v !== null);
    }
}
