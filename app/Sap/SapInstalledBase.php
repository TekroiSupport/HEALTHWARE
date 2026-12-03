<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * HWPL's installed capital equipment, read live from SAP's equipment cards (OINS), for the
 * Clinical Apps desk (docs/SPEC.md section 23.7). Read only. Fixed SQL, bound values, NOLOCK and
 * TOP (CLAUDE.md rule 2). Tests replace this class.
 *
 * SAP has no installation date (U_INSTAL is never set), so the delivery date stands in. Spares,
 * accessories, consumables and AMCs have equipment cards too; they are left out by their item
 * group's name (config crm.clinical_not_equipment_groups), as HWPL's group names mix the two.
 */
class SapInstalledBase
{
    /**
     * Active cards of capital equipment delivered since $since to these customers.
     *
     * @param  list<string>  $cards  SAP customer codes
     * @return list<array{sapCard: int, customer: string, item: string, name: string, serial: string, delivered: string|null, group: string}>
     */
    public function equipment(array $cards, string $since, int $limit = 1000): array
    {
        if ($cards === []) {
            return [];
        }
        $not = array_values(array_filter(array_map('trim', (array) config('crm.clinical_not_equipment_groups'))));
        $in = implode(',', array_fill(0, count($cards), '?'));
        $exclude = implode('', array_map(fn () => ' AND B.ItmsGrpNam NOT LIKE ?', $not));
        $rows = DB::connection('sap')->select(
            "SELECT TOP ({$limit}) I.insID, I.customer, I.itemCode, I.itemName, I.internalSN, I.manufSN,
                    CONVERT(char(10), I.dlvryDate, 23) AS dlv, B.ItmsGrpNam
             FROM OINS I WITH (NOLOCK)
             JOIN OITM T WITH (NOLOCK) ON T.ItemCode = I.itemCode
             JOIN OITB B WITH (NOLOCK) ON B.ItmsGrpCod = T.ItmsGrpCod
             WHERE I.status = 'A' AND I.customer IN ({$in}) AND I.dlvryDate >= ?{$exclude}
             ORDER BY I.dlvryDate DESC",
            [...$cards, $since, ...array_map(fn ($p) => '%'.str_replace(['%', '_'], ['[%]', '[_]'], $p).'%', $not)],
        );

        return array_map(fn ($r) => [
            'sapCard' => (int) $r->insID, 'customer' => (string) $r->customer, 'item' => (string) $r->itemCode, 'name' => (string) $r->itemName,
            'serial' => trim((string) $r->internalSN) !== '' ? trim((string) $r->internalSN) : trim((string) $r->manufSN),
            'delivered' => $r->dlv === null ? null : trim($r->dlv), 'group' => (string) $r->ItmsGrpNam,
        ], $rows);
    }
}
