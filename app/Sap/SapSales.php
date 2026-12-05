<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * Sales, receivables and installed base read from SAP for the reports (docs/SPEC.md section 16).
 * Read-only: fixed SQL, bound values, NOLOCK and TOP (CLAUDE.md rule 2). Tests replace this class.
 *
 * Like Targets: a line belongs to its own sales employee, else the document's; values are net of
 * GST and of the header discount. Cost is SAP's gross purchase price on the line, as SAP's own
 * gross profit uses it; lines without it have no cost.
 */
class SapSales
{
    /** SQL Server takes at most 2,100 parameters in one statement: longer customer lists go in parts. */
    private const CHUNK = 1000;

    /** Fixed document pairs: never from input. */
    private const DOCS = ['billed' => ['OINV', 'INV1'], 'credited' => ['ORIN', 'RIN1'], 'booked' => ['ORDR', 'RDR1']];

    /**
     * Document lines of the period.
     *
     * @param  'billed'|'credited'|'booked'  $kind
     * @param  list<int>|null  $slpCodes  null: everyone
     * @param  list<int>|null  $firms  manufacturers (principals); null: all
     * @return list<array{docNum: int, date: string, card: string, customer: string, item: string, name: string, firm: int|null, slp: int|null, quantity: float, net: float, cost: float|null}>
     */
    public function lines(string $kind, string $from, string $to, ?array $slpCodes, ?array $firms, int $limit = 5000): array
    {
        [$head, $line] = self::DOCS[$kind];
        [$where, $bind] = self::filters($slpCodes, $firms);
        $rows = DB::connection('sap')->select(
            "SELECT TOP ({$limit}) * FROM (
                SELECT H.DocNum, CONVERT(char(10), H.DocDate, 23) AS d, H.CardCode, H.CardName, L.ItemCode, L.Dscription, I.FirmCode,
                    CASE WHEN L.SlpCode > 0 THEN L.SlpCode ELSE H.SlpCode END AS slp, L.Quantity,
                    L.LineTotal * (1 - H.DiscPrcnt / 100) AS net,
                    CASE WHEN L.GrossBuyPr > 0 THEN L.GrossBuyPr * L.Quantity END AS cost
                FROM {$line} L WITH (NOLOCK)
                JOIN {$head} H WITH (NOLOCK) ON H.DocEntry = L.DocEntry
                LEFT JOIN OITM I WITH (NOLOCK) ON I.ItemCode = L.ItemCode
                WHERE H.CANCELED = 'N' AND H.DocDate >= ? AND H.DocDate <= ?
            ) X {$where} ORDER BY X.d, X.DocNum",
            [$from, $to, ...$bind],
        );

        return array_map(fn ($r) => [
            'docNum' => (int) $r->DocNum, 'date' => trim($r->d), 'card' => (string) $r->CardCode, 'customer' => (string) $r->CardName,
            'item' => (string) $r->ItemCode, 'name' => (string) $r->Dscription, 'firm' => $r->FirmCode === null ? null : (int) $r->FirmCode,
            'slp' => $r->slp === null ? null : (int) $r->slp, 'quantity' => (float) $r->Quantity, 'net' => round((float) $r->net, 2),
            'cost' => $r->cost === null ? null : round((float) $r->cost, 2),
        ], $rows);
    }

    /**
     * Quantity and value by item for the period.
     *
     * @param  'billed'|'credited'|'booked'  $kind
     * @param  list<int>|null  $slpCodes
     * @param  list<int>|null  $firms
     * @param  list<string>|null  $cards  customers; null: all
     * @return list<array{item: string, name: string, card: string|null, quantity: float, value: float}>
     */
    public function byItem(string $kind, string $from, string $to, ?array $slpCodes, ?array $firms, ?array $cards = null): array
    {
        if ($cards !== null && count($cards) > self::CHUNK) {
            return array_merge(...array_map(fn ($part) => $this->byItem($kind, $from, $to, $slpCodes, $firms, $part), array_chunk($cards, self::CHUNK)));
        }
        [$head, $line] = self::DOCS[$kind];
        [$where, $bind] = self::filters($slpCodes, $firms, $cards);
        $byCard = $cards !== null;
        $rows = DB::connection('sap')->select(
            'SELECT TOP 20000 X.ItemCode, MAX(X.Dscription) AS name, '.($byCard ? 'X.CardCode' : 'NULL AS CardCode').', SUM(X.Quantity) AS q, SUM(X.net) AS v FROM (
                SELECT H.CardCode, L.ItemCode, L.Dscription, I.FirmCode, CASE WHEN L.SlpCode > 0 THEN L.SlpCode ELSE H.SlpCode END AS slp,
                    L.Quantity, L.LineTotal * (1 - H.DiscPrcnt / 100) AS net
                FROM '.$line.' L WITH (NOLOCK)
                JOIN '.$head.' H WITH (NOLOCK) ON H.DocEntry = L.DocEntry
                LEFT JOIN OITM I WITH (NOLOCK) ON I.ItemCode = L.ItemCode
                WHERE H.CANCELED = \'N\' AND H.DocDate >= ? AND H.DocDate <= ?
            ) X '.$where.' GROUP BY X.ItemCode'.($byCard ? ', X.CardCode' : ''),
            [$from, $to, ...$bind],
        );

        return array_map(fn ($r) => ['item' => (string) $r->ItemCode, 'name' => (string) $r->name, 'card' => $r->CardCode === null ? null : (string) $r->CardCode,
            'quantity' => (float) $r->q, 'value' => round((float) $r->v, 2)], $rows);
    }

    /**
     * Open invoices with their balance, by customer.
     *
     * @param  list<string>|null  $cards  null: every customer
     * @return list<array{card: string, customer: string, docNum: int, due: string, balance: float}>
     */
    public function openInvoices(?array $cards): array
    {
        if ($cards === []) {
            return [];
        }
        if ($cards !== null && count($cards) > self::CHUNK) {
            return array_merge(...array_map(fn ($part) => $this->openInvoices($part), array_chunk($cards, self::CHUNK)));
        }
        $in = $cards === null ? '' : ' AND CardCode IN ('.implode(',', array_fill(0, count($cards), '?')).')';
        $rows = DB::connection('sap')->select(
            "SELECT TOP 20000 CardCode, CardName, DocNum, CONVERT(char(10), DocDueDate, 23) AS due, DocTotal - PaidToDate AS balance
             FROM OINV WITH (NOLOCK) WHERE DocStatus = 'O' AND CANCELED = 'N' AND DocTotal - PaidToDate > 0{$in} ORDER BY CardCode, DocDueDate",
            $cards ?? [],
        );

        return array_map(fn ($r) => ['card' => (string) $r->CardCode, 'customer' => (string) $r->CardName, 'docNum' => (int) $r->DocNum,
            'due' => trim($r->due), 'balance' => round((float) $r->balance, 2)], $rows);
    }

    /**
     * Equipment cards (installed base) of customers.
     *
     * @param  list<string>|null  $cards  null: every customer
     * @return list<array{card: string, customer: string, item: string, name: string, serial: string, delivered: string|null, installed: bool, warrantyEnd: string|null, contract: int|null, contractEnd: string|null, endUser: string|null}>
     */
    public function equipment(?array $cards, int $limit = 5000): array
    {
        if ($cards === []) {
            return [];
        }
        if ($cards !== null && count($cards) > self::CHUNK) {
            return array_slice(array_merge(...array_map(fn ($part) => $this->equipment($part, $limit), array_chunk($cards, self::CHUNK))), 0, $limit);
        }
        $in = $cards === null ? '' : ' AND I.customer IN ('.implode(',', array_fill(0, count($cards), '?')).')';
        $rows = DB::connection('sap')->select(
            "SELECT TOP ({$limit}) I.customer, I.custmrName, I.itemCode, I.itemName, I.internalSN, I.manufSN,
                    CONVERT(char(10), I.dlvryDate, 23) AS dlv, I.U_INSTAL, CONVERT(char(10), I.wrrntyEnd, 23) AS we,
                    I.contract, CONVERT(char(10), I.cntrctEnd, 23) AS ce, I.drctCsmNam
             FROM OINS I WITH (NOLOCK) WHERE I.status = 'A'{$in} ORDER BY I.customer, I.dlvryDate DESC",
            $cards ?? [],
        );

        return array_map(fn ($r) => [
            'card' => (string) $r->customer, 'customer' => (string) $r->custmrName, 'item' => (string) $r->itemCode, 'name' => (string) $r->itemName,
            'serial' => trim((string) $r->internalSN) !== '' ? trim((string) $r->internalSN) : trim((string) $r->manufSN),
            'delivered' => $r->dlv === null ? null : trim($r->dlv), 'installed' => $r->U_INSTAL === 'Y',
            'warrantyEnd' => $r->we === null ? null : trim($r->we), 'contract' => $r->contract === null ? null : (int) $r->contract,
            'contractEnd' => $r->ce === null ? null : trim($r->ce), 'endUser' => trim((string) $r->drctCsmNam) ?: null,
        ], $rows);
    }

    /**
     * @param  list<int>|null  $slp
     * @param  list<int>|null  $firms
     * @param  list<string>|null  $cards
     * @return array{0: string, 1: list<int|string>}
     */
    private static function filters(?array $slp, ?array $firms, ?array $cards = null): array
    {
        $where = [];
        $bind = [];
        foreach ([['X.slp', $slp], ['X.FirmCode', $firms], ['X.CardCode', $cards]] as [$col, $values]) {
            if ($values === null) {
                continue;
            }
            if ($values === []) {
                return ['WHERE 1 = 0', []];
            }
            $where[] = $col.' IN ('.implode(',', array_fill(0, count($values), '?')).')';
            $bind = [...$bind, ...$values];
        }

        return [$where === [] ? '' : 'WHERE '.implode(' AND ', $where), $bind];
    }
}
