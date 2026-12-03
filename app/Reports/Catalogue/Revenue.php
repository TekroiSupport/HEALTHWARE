<?php

namespace App\Reports\Catalogue;

use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\SapReport;

/**
 * R04: revenue with item detail, net of tax: invoice lines less credit-note lines.
 */
class Revenue extends SapReport
{
    private const LIMIT = 5000;

    public function code(): string
    {
        return 'R04';
    }

    public function title(): string
    {
        return 'Revenue with item detail';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function filters(): array
    {
        return ['period', 'principal', 'owner'];
    }

    public function description(): string
    {
        return 'Every invoice line of the period, and every credit-note line as a negative, net of GST and of the header discount, credited to the line\'s sales employee (else the document\'s), as SAP holds them.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'document', 'label' => 'Document'], ['key' => 'customer', 'label' => 'Customer'],
            ['key' => 'item', 'label' => 'Item'], ['key' => 'quantity', 'label' => 'Qty', 'type' => 'number'], ['key' => 'net', 'label' => 'Net revenue', 'type' => 'money'],
            ['key' => 'salesPerson', 'label' => 'Sales employee']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $slp = $this->salesEmployees($user, $f);
            $firms = $this->firms($f);
            $people = $this->people();
            $map = fn (array $l, string $doc, float $sign) => ['date' => $l['date'], 'document' => "{$doc} {$l['docNum']}", 'customer' => "{$l['customer']} ({$l['card']})",
                'item' => trim("{$l['name']} · {$l['item']}", ' ·'), 'quantity' => $sign * $l['quantity'], 'net' => round($sign * $l['net'], 2),
                'salesPerson' => $people[$l['slp']] ?? ($l['slp'] ? "SAP {$l['slp']}" : null)];
            $invoices = $this->sap()->lines('billed', $f->from, $f->to, $slp, $firms, self::LIMIT);
            $credits = $this->sap()->lines('credited', $f->from, $f->to, $slp, $firms, self::LIMIT);
            $rows = collect([...array_map(fn ($l) => $map($l, 'Invoice', 1.0), $invoices), ...array_map(fn ($l) => $map($l, 'Credit note', -1.0), $credits)])
                ->sortBy('date')->values()->all();

            return ['rows' => $rows, 'totals' => ['document' => count($invoices).' invoice lines · '.count($credits).' credit-note lines', 'net' => round(array_sum(array_column($rows, 'net')), 2)],
                'notes' => count($invoices) >= self::LIMIT || count($credits) >= self::LIMIT ? ['Only the first '.self::LIMIT.' lines of each are shown: narrow the period or filters.'] : []];
        });
    }
}
