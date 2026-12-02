<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * Read-only SQL on HWPL's SAP for the cache sync and the preflight (docs/SPEC.md sections 2.1, 19).
 *
 * Every statement is fixed text with bound values; "?" lists are built from the number of
 * values, never from the values (CLAUDE.md rule 2). Every table read uses NOLOCK and TOP.
 * Tests replace this class with a fake.
 */
class SapCatalog
{
    public function configured(): bool
    {
        return (string) config('database.connections.sap.host') !== '' && (string) config('database.connections.sap.database') !== '';
    }

    /**
     * @return array<string, int> price list name => number
     */
    public function priceLists(): array
    {
        $rows = DB::connection('sap')->select('SELECT TOP 1000 ListNum, ListName FROM OPLN WITH (NOLOCK)');

        return collect($rows)->mapWithKeys(fn ($r) => [trim((string) $r->ListName) => (int) $r->ListNum])->all();
    }

    /**
     * Items of the given manufacturers after an item code, in item code order, with their MRP.
     *
     * @param  list<int>  $firms
     * @return list<array{code: string, name: string, part: string|null, firm: int, group: string, serial: bool, sellable: bool, mrp: float|null, updated: string|null}>
     */
    public function items(array $firms, int $mrpList, string $after, ?string $since, int $limit): array
    {
        $in = implode(',', array_fill(0, count($firms), '?'));
        $sql = 'SELECT TOP (?) I.ItemCode, I.ItemName, I.SuppCatNum, I.FirmCode, G.ItmsGrpNam, I.ManSerNum, I.SellItem, I.frozenFor,
                    CONVERT(char(10), I.UpdateDate, 23) AS UpdateDate, P.Price AS Mrp
                FROM OITM I WITH (NOLOCK)
                JOIN OITB G WITH (NOLOCK) ON G.ItmsGrpCod = I.ItmsGrpCod
                LEFT JOIN ITM1 P WITH (NOLOCK) ON P.ItemCode = I.ItemCode AND P.PriceList = ?
                WHERE I.FirmCode IN ('.$in.') AND I.ItemCode > ?'
                .($since === null ? '' : ' AND I.UpdateDate >= ?')
                .' ORDER BY I.ItemCode';
        $bindings = [$limit, $mrpList, ...$firms, $after, ...($since === null ? [] : [$since])];

        return array_map(fn ($r) => [
            'code' => (string) $r->ItemCode,
            'name' => (string) $r->ItemName,
            'part' => $r->SuppCatNum === null ? null : (string) $r->SuppCatNum,
            'firm' => (int) $r->FirmCode,
            'group' => (string) $r->ItmsGrpNam,
            'serial' => $r->ManSerNum === 'Y',
            'sellable' => $r->SellItem === 'Y' && $r->frozenFor !== 'Y',
            'mrp' => $r->Mrp === null ? null : (float) $r->Mrp,
            'updated' => $r->UpdateDate === null ? null : trim((string) $r->UpdateDate),
        ], DB::connection('sap')->select($sql, $bindings));
    }

    /**
     * Prices above 0 of some items on some price lists.
     *
     * @param  list<string>  $items
     * @param  list<int>  $lists
     * @return array<string, array<int, float>> item => list => price
     */
    public function prices(array $items, array $lists): array
    {
        if ($items === [] || $lists === []) {
            return [];
        }
        $sql = 'SELECT TOP 20000 ItemCode, PriceList, Price FROM ITM1 WITH (NOLOCK)
                WHERE PriceList IN ('.implode(',', array_fill(0, count($lists), '?')).')
                AND ItemCode IN ('.implode(',', array_fill(0, count($items), '?')).') AND Price > 0';

        $out = [];
        foreach (DB::connection('sap')->select($sql, [...$lists, ...$items]) as $r) {
            $out[(string) $r->ItemCode][(int) $r->PriceList] = (float) $r->Price;
        }

        return $out;
    }

    /**
     * @return list<array{code: int, name: string, active: bool}>
     */
    public function salesEmployees(): array
    {
        return array_map(
            fn ($r) => ['code' => (int) $r->SlpCode, 'name' => trim((string) $r->SlpName), 'active' => $r->Active === 'Y'],
            DB::connection('sap')->select('SELECT TOP 5000 SlpCode, SlpName, Active FROM OSLP WITH (NOLOCK) WHERE SlpCode >= 0'),
        );
    }

    /**
     * @return list<string> "TABLE.Alias" of the user fields that exist
     */
    public function userFields(): array
    {
        return array_map(fn ($r) => trim((string) $r->TableID).'.'.trim((string) $r->AliasID),
            DB::connection('sap')->select('SELECT TOP 20000 TableID, AliasID FROM CUFD WITH (NOLOCK)'));
    }

    /**
     * @return list<string> user tables that exist, without the "@"
     */
    public function userTables(): array
    {
        return array_map(fn ($r) => trim((string) $r->TableName), DB::connection('sap')->select('SELECT TOP 2000 TableName FROM OUTB WITH (NOLOCK)'));
    }

    /**
     * @param  list<string>  $codes
     * @return list<string> the ones that exist
     */
    public function existing(string $what, array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        // fixed table and column per kind: never from input
        [$table, $column] = match ($what) {
            'warehouse' => ['OWHS', 'WhsCode'],
            'partner' => ['OCRD', 'CardCode'],
            'tax' => ['OSTC', 'Code'],
            'state' => ['OCST', 'Code'],
        };
        $sql = "SELECT TOP 2000 {$column} AS c FROM {$table} WITH (NOLOCK) WHERE {$column} IN (".implode(',', array_fill(0, count($codes), '?')).')';

        return array_map(fn ($r) => trim((string) $r->c), DB::connection('sap')->select($sql, $codes));
    }

    /**
     * The numbering series, if it is a business partner series.
     *
     * @return array{name: string, locked: bool}|null
     */
    public function partnerSeries(int $series): ?array
    {
        $r = DB::connection('sap')->selectOne("SELECT TOP 1 SeriesName, Locked FROM NNM1 WITH (NOLOCK) WHERE ObjectCode = '2' AND Series = ?", [$series]);

        return $r === null ? null : ['name' => trim((string) $r->SeriesName), 'locked' => $r->Locked === 'Y'];
    }

    public function companyState(): ?string
    {
        return DB::connection('sap')->selectOne('SELECT TOP 1 State FROM OADM WITH (NOLOCK)')?->State;
    }
}
