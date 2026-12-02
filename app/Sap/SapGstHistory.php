<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * Lines per item and GST rate on SAP invoices and quotations since a date, read-only by SQL
 * (CLAUDE.md rule 1). Only HWPL's GST codes are counted.
 */
class SapGstHistory
{
    private const SQL = <<<'SQL'
        SELECT TOP 200000 X.ItemCode AS item, X.rate, COUNT(*) AS n FROM (
            SELECT L.ItemCode, CASE WHEN L.TaxCode IN ('IGST18','CSGST18') THEN 18 WHEN L.TaxCode IN ('IGST5','CSGST5') THEN 5 WHEN L.TaxCode IN ('IGST0','CSGST0') THEN 0 END AS rate
            FROM INV1 L WITH (NOLOCK) WHERE L.DocDate >= ?
            UNION ALL
            SELECT L.ItemCode, CASE WHEN L.TaxCode IN ('IGST18','CSGST18') THEN 18 WHEN L.TaxCode IN ('IGST5','CSGST5') THEN 5 WHEN L.TaxCode IN ('IGST0','CSGST0') THEN 0 END AS rate
            FROM QUT1 L WITH (NOLOCK) WHERE L.DocDate >= ?
        ) X WHERE X.rate IS NOT NULL GROUP BY X.ItemCode, X.rate
        SQL;

    /**
     * @return list<array{item: string, rate: int, n: int}>
     */
    public function since(string $date): array
    {
        return array_map(
            fn ($r) => ['item' => (string) $r->item, 'rate' => (int) $r->rate, 'n' => (int) $r->n],
            DB::connection('sap')->select(self::SQL, [$date, $date]),
        );
    }
}
