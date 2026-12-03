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

    /**
     * Customers and leads after a card code, in card code order, with their bill-to address.
     *
     * @return list<array<string, mixed>>
     */
    public function partners(string $after, ?string $since, int $limit): array
    {
        $sql = "SELECT TOP (?) C.CardCode, C.CardName, C.CardType, C.Phone1, C.Phone2, C.Cellular, C.E_Mail,
                    COALESCE(NULLIF(A.City, ''), C.City) AS City, A.State, A.ZipCode, A.GSTRegnNo, C.SlpCode, C.GroupCode, C.frozenFor,
                    CONVERT(char(10), C.UpdateDate, 23) AS UpdateDate
                FROM OCRD C WITH (NOLOCK)
                LEFT JOIN CRD1 A WITH (NOLOCK) ON A.CardCode = C.CardCode AND A.AdresType = 'B' AND A.Address = C.BillToDef
                WHERE C.CardType IN ('C', 'L') AND C.CardCode > ?"
                .($since === null ? '' : ' AND C.UpdateDate >= ?')
                .' ORDER BY C.CardCode';

        return array_map(fn ($r) => [
            'card_code' => (string) $r->CardCode,
            'name' => mb_substr((string) $r->CardName, 0, 100),
            'card_type' => (string) $r->CardType,
            'gstin' => self::blank($r->GSTRegnNo),
            'phone1' => self::blank($r->Phone1),
            'phone2' => self::blank($r->Phone2),
            'cellular' => self::blank($r->Cellular),
            'email' => self::blank($r->E_Mail),
            'city' => self::blank($r->City),
            'state' => self::blank($r->State),
            'zip' => self::blank($r->ZipCode),
            'slp_code' => $r->SlpCode === null || (int) $r->SlpCode < 0 ? null : (int) $r->SlpCode,
            'group_code' => $r->GroupCode === null ? null : (int) $r->GroupCode,
            'frozen' => $r->frozenFor === 'Y',
            'sap_updated_on' => self::blank($r->UpdateDate),
        ], DB::connection('sap')->select($sql, [$limit, $after, ...($since === null ? [] : [$since])]));
    }

    private static function blank(mixed $v): ?string
    {
        $v = $v === null ? '' : trim((string) $v);

        return $v === '' ? null : $v;
    }

    /**
     * Free stock in the sales warehouses and quantity on open principal purchase orders,
     * for the principal order forecast (docs/SPEC.md section 10).
     *
     * @param  list<string>  $items
     * @param  list<string>  $warehouses
     * @return array<string, array{available: float, onOrder: float}>
     */
    public function stockAndOrders(array $items, array $warehouses): array
    {
        if ($items === [] || $warehouses === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($items, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $stock = DB::connection('sap')->select(
                'SELECT TOP 5000 ItemCode, SUM(OnHand - IsCommited) AS available FROM OITW WITH (NOLOCK)
                 WHERE ItemCode IN ('.$in.') AND WhsCode IN ('.implode(',', array_fill(0, count($warehouses), '?')).') GROUP BY ItemCode',
                [...$chunk, ...$warehouses],
            );
            foreach ($stock as $r) {
                $out[(string) $r->ItemCode]['available'] = (float) $r->available;
            }
            $orders = DB::connection('sap')->select(
                'SELECT TOP 5000 L.ItemCode, SUM(L.OpenQty) AS on_order FROM POR1 L WITH (NOLOCK) JOIN OPOR H WITH (NOLOCK) ON H.DocEntry = L.DocEntry
                 WHERE L.ItemCode IN ('.$in.") AND H.DocStatus = 'O' AND H.CANCELED = 'N' AND L.LineStatus = 'O' GROUP BY L.ItemCode",
                $chunk,
            );
            foreach ($orders as $r) {
                $out[(string) $r->ItemCode]['onOrder'] = (float) $r->on_order;
            }
        }

        return array_map(fn ($v) => ['available' => $v['available'] ?? 0.0, 'onOrder' => $v['onOrder'] ?? 0.0], $out);
    }
}
