<?php

namespace App\Reports\Catalogue;

use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Reports\SapReport;

/**
 * R05: GM by invoiced transaction. NSM only (section 16).
 */
class GrossMargin extends SapReport
{
    public function code(): string
    {
        return 'R05';
    }

    public function title(): string
    {
        return 'GM by invoiced transactions';
    }

    public function access(): string
    {
        return 'N';
    }

    public function allows(User $user): bool
    {
        // GM is the NSM's alone, not every national role's
        return parent::allows($user) && $this->seesGm($user);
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
        return 'Per invoice and credit note of the period: net revenue, cost (SAP\'s purchase price on the line, as SAP\'s own gross profit uses it) and GM. GM % counts only lines that have a cost in SAP.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'document', 'label' => 'Document'], ['key' => 'customer', 'label' => 'Customer'],
            ['key' => 'revenue', 'label' => 'Net revenue', 'type' => 'money'], ['key' => 'cost', 'label' => 'Cost', 'type' => 'money'], ['key' => 'gm', 'label' => 'GM', 'type' => 'money'],
            ['key' => 'gmPercent', 'label' => 'GM %', 'type' => 'percent'], ['key' => 'uncosted', 'label' => 'Revenue without cost', 'type' => 'money']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $slp = $this->salesEmployees($user, $f);
            $firms = $this->firms($f);
            $docs = [];
            foreach (['billed' => ['Invoice', 1.0], 'credited' => ['Credit note', -1.0]] as $kind => [$label, $sign]) {
                foreach ($this->sap()->lines($kind, $f->from, $f->to, $slp, $firms, 20000) as $l) {
                    $key = "{$label} {$l['docNum']}";
                    $docs[$key] ??= ['date' => $l['date'], 'document' => $key, 'customer' => "{$l['customer']} ({$l['card']})", 'revenue' => 0.0, 'costedRevenue' => 0.0, 'cost' => 0.0, 'uncosted' => 0.0];
                    $docs[$key]['revenue'] += $sign * $l['net'];
                    if ($l['cost'] === null) {
                        $docs[$key]['uncosted'] += $sign * $l['net'];
                    } else {
                        $docs[$key]['costedRevenue'] += $sign * $l['net'];
                        $docs[$key]['cost'] += $sign * $l['cost'];
                    }
                }
            }
            $rows = collect($docs)->map(fn ($d) => ['date' => $d['date'], 'document' => $d['document'], 'customer' => $d['customer'], 'revenue' => round($d['revenue'], 2),
                'cost' => round($d['cost'], 2), 'gm' => round($d['costedRevenue'] - $d['cost'], 2),
                'gmPercent' => Report::share($d['costedRevenue'] - $d['cost'], $d['costedRevenue']), 'uncosted' => round($d['uncosted'], 2), 'costedRevenue' => $d['costedRevenue']])
                ->sortBy('date')->values();
            $costed = (float) $rows->sum('costedRevenue');
            $uncosted = (float) $rows->sum('uncosted');

            return ['rows' => $rows->map(fn ($r) => array_diff_key($r, ['costedRevenue' => 1]))->all(),
                'totals' => ['document' => $rows->count().' documents', 'revenue' => round((float) $rows->sum('revenue'), 2), 'cost' => round((float) $rows->sum('cost'), 2),
                    'gm' => round((float) $rows->sum('gm'), 2), 'gmPercent' => Report::share((float) $rows->sum('gm'), $costed), 'uncosted' => round($uncosted, 2)],
                'notes' => $uncosted != 0.0 ? [sprintf('%s%% of the revenue has no cost in SAP; GM %% is over the revenue that has one.', Report::share(abs($uncosted), abs((float) $rows->sum('revenue'))) ?? 0)] : []];
        });
    }
}
