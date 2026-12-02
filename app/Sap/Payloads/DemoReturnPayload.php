<?php

namespace App\Sap\Payloads;

use App\Models\Demo;

/**
 * A demo back in the warehouse as a SAP Inventory Transfer (OWTR) from the customer-place
 * demo warehouse back to the unit's demo warehouse (docs/SPEC.md sections 6, 11.2).
 *
 * As on HWPL's own return transfers, the business partner is Healthware's branch for that
 * warehouse (for example DEMO-HYD → C00963 Healthware Pvt Ltd - Hyderabad), from the
 * setting crm.demo_return_partners. The same lines and serial number go back.
 * The queue posts it after the dispatch transfer and adds U_CRMUUID.
 */
final class DemoReturnPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function from(Demo $d, string $branchCardCode, string $siteWarehouse): array
    {
        $to = $d->unit->warehouse_code;

        return [
            'CardCode' => $branchCardCode,
            'DocDate' => $d->returned_on->toDateString(),
            'FromWarehouse' => $siteWarehouse,
            'ToWarehouse' => $to,
            'Comments' => mb_substr("Demo {$d->demo_no} returned · {$d->unit->serial} · condition ".($d->return_condition === 'GOOD' ? 'good' : 'needs service'), 0, 254),
            'U_DemoNo' => $d->demo_no,
            'StockTransferLines' => DemoDispatchPayload::lines($d, $siteWarehouse, $to),
        ];
    }
}
