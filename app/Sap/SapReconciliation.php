<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * What SAP holds under the CRM's ids, for the nightly reconciliation (docs/SPEC.md section 6).
 * Read-only SQL with bound parameters; table and column names come from DocumentType only.
 */
class SapReconciliation
{
    /**
     * @param  list<string>  $uuids
     * @return array<string, array{key: string, cancelled: bool, total: ?float}> by CRM id
     */
    public function documents(DocumentType $type, array $uuids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($uuids)), 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $key = $type->keyColumn();
            $cancelled = in_array($type, [DocumentType::BusinessPartner, DocumentType::EquipmentCard], true) ? "'N'" : 'h.CANCELED';
            $lines = match ($type) {
                DocumentType::Quotation => 'QUT1',
                DocumentType::SalesOrder => 'RDR1',
                default => null,
            };
            $total = $lines ? "(SELECT SUM(l.LineTotal) FROM {$lines} l WITH (NOLOCK) WHERE l.DocEntry = h.DocEntry)" : 'NULL';
            $rows = DB::connection('sap')->select(
                "SELECT TOP 1000 h.U_CRMUUID AS uuid, h.{$key} AS sap_key, {$cancelled} AS cancelled, {$total} AS total FROM {$type->table()} h WITH (NOLOCK) WHERE h.U_CRMUUID IN ({$in})",
                $chunk,
            );
            foreach ($rows as $r) {
                $out[(string) $r->uuid] = ['key' => (string) $r->sap_key, 'cancelled' => $r->cancelled === 'Y', 'total' => $r->total === null ? null : (float) $r->total];
            }
        }

        return $out;
    }

    /**
     * CRM ids on SAP documents of a type created since a date.
     *
     * @return list<string>
     */
    public function idsSince(DocumentType $type, string $since): array
    {
        $created = $type === DocumentType::EquipmentCard ? 'createDate' : 'CreateDate';

        return array_map(fn ($r) => (string) $r->uuid, DB::connection('sap')->select(
            "SELECT TOP 5000 U_CRMUUID AS uuid FROM {$type->table()} WITH (NOLOCK) WHERE U_CRMUUID IS NOT NULL AND U_CRMUUID <> '' AND {$created} >= ?",
            [$since],
        ));
    }
}
