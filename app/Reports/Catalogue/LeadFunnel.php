<?php

namespace App\Reports\Catalogue;

use App\Domain\Leads\LeadStatus;
use App\Domain\Lookups\LookupList;
use App\Models\Lookup;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R15: the lead funnel by source: where each source's leads are now, conversion and why leads were closed.
 */
class LeadFunnel extends LeadReport
{
    public function code(): string
    {
        return 'R15';
    }

    public function title(): string
    {
        return 'Lead funnel by source';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function description(): string
    {
        return 'Leads created in the period, by source and by where they stand now; conversion to opportunity; the most common closure reason.';
    }

    public function columns(User $user): array
    {
        $cols = [['key' => 'source', 'label' => 'Source'], ['key' => 'total', 'label' => 'Leads', 'type' => 'number']];
        foreach (LeadStatus::cases() as $s) {
            $cols[] = ['key' => $s->value, 'label' => $s->label(), 'type' => 'number'];
        }

        return [...$cols, ['key' => 'conversion', 'label' => 'Converted %', 'type' => 'percent'], ['key' => 'topReason', 'label' => 'Main closure reason']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $leads = $this->leads($user, $f)->limit(20000)->get(['leads.id', 'source', 'status', 'closure_reason']);
        $sources = array_column(Lookup::options(LookupList::LeadSource), 'label', 'code');
        $reasons = array_column(Lookup::options(LookupList::ClosureReason), 'label', 'code');

        $row = function (string $label, $group) use ($reasons) {
            $r = ['source' => $label, 'total' => $group->count()];
            foreach (LeadStatus::cases() as $s) {
                $r[$s->value] = $group->filter(fn ($l) => $l->status === $s)->count();
            }
            $top = $group->pluck('closure_reason')->filter()->countBy()->sortDesc()->keys()->first();

            return [...$r, 'conversion' => Report::share($r[LeadStatus::Converted->value], $r['total']), 'topReason' => $top === null ? null : ($reasons[$top] ?? $top)];
        };
        $rows = $leads->groupBy('source')->map(fn ($g, $source) => $row($sources[$source] ?? $source, $g))->sortByDesc('total')->values()->all();

        return ['rows' => $rows, 'totals' => $row('All sources', $leads)];
    }
}
