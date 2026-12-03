<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * Serial-tracked units delivered in SAP, read live and read-only (docs/SPEC.md section 12).
 *
 * SAP creates an equipment card (OINS) for each serial when a delivery posts. The card names
 * its delivery, and the delivery line its sales order, so serials are found per sales order.
 * Fixed SQL, bound values, NOLOCK and TOP (CLAUDE.md rule 2). Tests replace this class.
 */
class SapSerials
{
    private const COLUMNS = 'I.insID, I.itemCode, I.itemName, I.internalSN, I.manufSN, I.deliveryNo,
        CONVERT(char(10), I.dlvryDate, 23) AS delivered, I.U_INSTAL, I.customer, I.directCsmr, I.drctCsmNam';

    /**
     * The units delivered against these sales orders.
     *
     * @param  list<int>  $orderEntries  sales order DocEntry values
     * @return list<array{card: int, order: int, item: string, name: string, serial: string, deliveryNo: int, delivered: string, installed: bool, customer: string, directCustomer: string|null}>
     */
    public function forOrders(array $orderEntries): array
    {
        if ($orderEntries === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($orderEntries), '?'));
        $rows = DB::connection('sap')->select(
            'SELECT TOP 2000 '.self::COLUMNS.', D.BaseEntry
             FROM OINS I WITH (NOLOCK)
             JOIN (SELECT DISTINCT L.DocEntry, L.ItemCode, L.BaseEntry FROM DLN1 L WITH (NOLOCK) WHERE L.BaseType = 17 AND L.BaseEntry IN ('.$in.')) D
               ON D.DocEntry = I.delivery AND D.ItemCode = I.itemCode
             ORDER BY I.itemCode, I.insID',
            array_map('intval', $orderEntries),
        );

        return array_map(fn ($r) => self::row($r, (int) $r->BaseEntry), $rows);
    }

    /**
     * Units whose serial starts with the text, with the sales order each came from (0 when none).
     *
     * @return list<array{card: int, order: int, item: string, name: string, serial: string, deliveryNo: int, delivered: string, installed: bool, customer: string, directCustomer: string|null}>
     */
    public function search(string $serial): array
    {
        $rows = DB::connection('sap')->select(
            'SELECT TOP 20 '.self::COLUMNS.', ISNULL(D.BaseEntry, 0) AS BaseEntry
             FROM OINS I WITH (NOLOCK)
             OUTER APPLY (SELECT TOP 1 L.BaseEntry FROM DLN1 L WITH (NOLOCK)
                          WHERE L.DocEntry = I.delivery AND L.ItemCode = I.itemCode AND L.BaseType = 17) D
             WHERE I.internalSN LIKE ? OR I.manufSN LIKE ?
             ORDER BY I.insID DESC',
            [self::prefix($serial), self::prefix($serial)],
        );

        return array_map(fn ($r) => self::row($r, (int) $r->BaseEntry), $rows);
    }

    /**
     * The units SAP delivered to a business partner (a dealer), newest first.
     *
     * @return list<array{card: int, order: int, item: string, name: string, serial: string, deliveryNo: int, delivered: string, installed: bool, customer: string, directCustomer: string|null}>
     */
    public function forCustomer(string $cardCode): array
    {
        $rows = DB::connection('sap')->select(
            'SELECT TOP 300 '.self::COLUMNS.', 0 AS BaseEntry FROM OINS I WITH (NOLOCK) WHERE I.customer = ? ORDER BY I.insID DESC',
            [$cardCode],
        );

        return array_map(fn ($r) => self::row($r, 0), $rows);
    }

    /**
     * "ab%" for LIKE, with LIKE's own wildcards in the text taken literally.
     */
    private static function prefix(string $text): string
    {
        return str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $text).'%';
    }

    /**
     * @return array{card: int, order: int, item: string, name: string, serial: string, deliveryNo: int, delivered: string, installed: bool, customer: string, directCustomer: string|null}
     */
    private static function row(object $r, int $order): array
    {
        $serial = trim((string) $r->internalSN) !== '' ? trim((string) $r->internalSN) : trim((string) $r->manufSN);

        return [
            'card' => (int) $r->insID,
            'order' => $order,
            'item' => (string) $r->itemCode,
            'name' => (string) $r->itemName,
            'serial' => $serial,
            'deliveryNo' => (int) $r->deliveryNo,
            'delivered' => trim((string) $r->delivered),
            'installed' => $r->U_INSTAL === 'Y',
            'customer' => (string) $r->customer,
            'directCustomer' => trim((string) $r->directCsmr) === '' ? null : trim((string) $r->directCsmr),
        ];
    }
}
