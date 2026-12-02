<?php

namespace App\Sap\Payloads;

use App\Models\Demo;
use App\Models\DemoLine;

/**
 * A dispatched demo as a SAP Inventory Transfer (OWTR) from the unit's demo warehouse to
 * the customer-place demo warehouse (docs/SPEC.md sections 5, 6, 19).
 *
 * This is how HWPL moves demo units in SAP today (for example DEMO-BAN → DEMO-CUS with
 * the hospital as business partner), so stock by warehouse and the existing reports
 * keep working:
 * - the unit goes by serial number on the line of its item, and the BOM lines go with it;
 * - U_DemoNo is HWPL's existing demo number field; the queue adds U_CRMUUID.
 */
final class DemoDispatchPayload
{
    /**
     * @param  string|null  $cardCode  the account's SAP code, or null to take it from the business partner job it waits for
     * @return array<string, mixed>
     */
    public static function from(Demo $d, ?string $cardCode, string $siteWarehouse): array
    {
        $from = $d->unit->warehouse_code;

        return [
            'CardCode' => $cardCode ?? '{{parent.CardCode}}',
            'DocDate' => $d->dispatched_at->toDateString(),
            'FromWarehouse' => $from,
            'ToWarehouse' => $siteWarehouse,
            'Comments' => mb_substr("Demo {$d->demo_no} · {$d->unit->model} {$d->unit->serial} · ".$d->starts_on->format('j M').' to '.$d->ends_on->format('j M Y')." · {$d->site}", 0, 254),
            'U_DemoNo' => $d->demo_no,
            'StockTransferLines' => self::lines($d, $from, $siteWarehouse),
        ];
    }

    /**
     * The unit's line first, with its serial number; then the rest of the BOM.
     * When the BOM already lists the unit's item, that line carries the serial.
     *
     * @return list<array<string, mixed>>
     */
    public static function lines(Demo $d, string $from, string $to): array
    {
        $unit = $d->unit;
        $lines = [[
            'ItemCode' => $unit->item_code,
            'Quantity' => 1.0,
            'FromWarehouseCode' => $from,
            'WarehouseCode' => $to,
            'SerialNumbers' => [['InternalSerialNumber' => $unit->serial, 'Quantity' => 1.0]],
        ]];

        $unitListed = false;
        foreach ($d->lines as $l) {
            /** @var DemoLine $l */
            if ($l->item_code === $unit->item_code && ! $unitListed) {
                $unitListed = true;

                continue;
            }
            $lines[] = ['ItemCode' => $l->item_code, 'Quantity' => (float) $l->quantity, 'FromWarehouseCode' => $from, 'WarehouseCode' => $to];
        }

        return $lines;
    }
}
