<?php

namespace App\Sap;

use Illuminate\Support\Facades\DB;

/**
 * An account's SAP financials for Account 360, read live and read-only (docs/SPEC.md
 * sections 2.1, 8.1): open invoices, open orders, invoicing history and what they buy.
 * Never cached. Fixed SQL, bound values, NOLOCK and TOP (CLAUDE.md rule 2).
 * Tests replace this class with a fake.
 */
class SapAccountFinancials
{
    /**
     * @return array{openInvoices: list<array<string, mixed>>, credits: float, openOrders: list<array<string, mixed>>, invoices: list<array<string, mixed>>, years: list<array{year: string, total: float, count: int}>, topItems: list<array<string, mixed>>}
     */
    public function for(string $cardCode, string $itemsSince): array
    {
        $sap = DB::connection('sap');

        $openInvoices = $this->openInvoices($cardCode);

        $credits = (float) ($sap->selectOne(
            "SELECT TOP 1 SUM(DocTotal - PaidToDate) AS open_credit FROM ORIN WITH (NOLOCK) WHERE CardCode = ? AND DocStatus = 'O' AND CANCELED = 'N'",
            [$cardCode],
        )?->open_credit ?? 0);

        $openOrders = array_map(fn ($r) => [
            'docNum' => (int) $r->DocNum, 'date' => trim($r->d), 'due' => trim($r->due), 'ref' => $r->NumAtCard, 'total' => (float) $r->DocTotal,
        ], $sap->select(
            "SELECT TOP 100 DocNum, CONVERT(char(10), DocDate, 23) AS d, CONVERT(char(10), DocDueDate, 23) AS due, NumAtCard, DocTotal
             FROM ORDR WITH (NOLOCK) WHERE CardCode = ? AND DocStatus = 'O' AND CANCELED = 'N' ORDER BY DocDate DESC",
            [$cardCode],
        ));

        $invoices = array_map(fn ($r) => [
            'docNum' => (int) $r->DocNum, 'date' => trim($r->d), 'total' => (float) $r->DocTotal, 'open' => $r->DocStatus === 'O',
        ], $sap->select(
            "SELECT TOP 30 DocNum, CONVERT(char(10), DocDate, 23) AS d, DocTotal, DocStatus
             FROM OINV WITH (NOLOCK) WHERE CardCode = ? AND CANCELED = 'N' ORDER BY DocDate DESC, DocNum DESC",
            [$cardCode],
        ));

        // by Indian financial year, April to March
        $years = array_map(fn ($r) => ['year' => $r->fy.'–'.substr((string) ($r->fy + 1), -2), 'total' => (float) $r->total, 'count' => (int) $r->n], $sap->select(
            "SELECT TOP 10 CASE WHEN MONTH(DocDate) >= 4 THEN YEAR(DocDate) ELSE YEAR(DocDate) - 1 END AS fy, SUM(DocTotal) AS total, COUNT(*) AS n
             FROM OINV WITH (NOLOCK) WHERE CardCode = ? AND CANCELED = 'N'
             GROUP BY CASE WHEN MONTH(DocDate) >= 4 THEN YEAR(DocDate) ELSE YEAR(DocDate) - 1 END
             ORDER BY fy DESC",
            [$cardCode],
        ));

        $topItems = array_map(fn ($r) => [
            'itemCode' => (string) $r->ItemCode, 'name' => (string) $r->name, 'quantity' => (float) $r->qty, 'value' => (float) $r->value, 'last' => trim($r->last),
        ], $sap->select(
            "SELECT TOP 15 L.ItemCode, MAX(L.Dscription) AS name, SUM(L.Quantity) AS qty, SUM(L.LineTotal) AS value, MAX(CONVERT(char(10), H.DocDate, 23)) AS last
             FROM INV1 L WITH (NOLOCK) JOIN OINV H WITH (NOLOCK) ON H.DocEntry = L.DocEntry
             WHERE H.CardCode = ? AND H.CANCELED = 'N' AND H.DocDate >= ?
             GROUP BY L.ItemCode ORDER BY SUM(L.LineTotal) DESC",
            [$cardCode, $itemsSince],
        ));

        return compact('openInvoices', 'credits', 'openOrders', 'invoices', 'years', 'topItems');
    }

    /**
     * Open invoices with their balance, earliest due first: Account 360 and the credit check (section 13, step 3).
     *
     * @return list<array{docNum: int, date: string, due: string, ref: string|null, total: float, balance: float}>
     */
    public function openInvoices(string $cardCode): array
    {
        return array_map(fn ($r) => [
            'docNum' => (int) $r->DocNum, 'date' => trim($r->d), 'due' => trim($r->due), 'ref' => $r->NumAtCard,
            'total' => (float) $r->DocTotal, 'balance' => round((float) $r->DocTotal - (float) $r->PaidToDate, 2),
        ], DB::connection('sap')->select(
            "SELECT TOP 200 DocNum, CONVERT(char(10), DocDate, 23) AS d, CONVERT(char(10), DocDueDate, 23) AS due, NumAtCard, DocTotal, PaidToDate
             FROM OINV WITH (NOLOCK) WHERE CardCode = ? AND DocStatus = 'O' AND CANCELED = 'N' ORDER BY DocDueDate",
            [$cardCode],
        ));
    }

    /**
     * Advances received from a customer since a date (the robotic 10% advance, section 13):
     * on-account incoming payments, as HWPL takes most advances, and paid down payment invoices.
     *
     * @return array{total: float, receipts: list<array{docNum: int, date: string, amount: float, kind: string}>}
     */
    public function advancesSince(string $cardCode, string $since): array
    {
        $rows = DB::connection('sap')->select(
            "SELECT TOP 50 DocNum, CONVERT(char(10), DocDate, 23) AS d, NoDocSum AS amount, 'Advance receipt' AS kind
             FROM ORCT WITH (NOLOCK) WHERE CardCode = ? AND Canceled = 'N' AND PayNoDoc = 'Y' AND NoDocSum > 0 AND DocDate >= ?
             UNION ALL
             SELECT TOP 50 DocNum, CONVERT(char(10), DocDate, 23) AS d, PaidToDate AS amount, 'Down payment invoice' AS kind
             FROM ODPI WITH (NOLOCK) WHERE CardCode = ? AND CANCELED = 'N' AND PaidToDate > 0 AND DocDate >= ?
             ORDER BY d",
            [$cardCode, $since, $cardCode, $since],
        );
        $receipts = array_map(fn ($r) => ['docNum' => (int) $r->DocNum, 'date' => trim($r->d), 'amount' => round((float) $r->amount, 2), 'kind' => (string) $r->kind], $rows);

        return ['total' => round(array_sum(array_column($receipts, 'amount')), 2), 'receipts' => $receipts];
    }
}
