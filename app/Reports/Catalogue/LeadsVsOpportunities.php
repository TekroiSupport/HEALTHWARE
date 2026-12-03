<?php

namespace App\Reports\Catalogue;

use App\Domain\Leads\LeadStatus;
use App\Models\Opportunity;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R16: leads against the opportunities and orders they became, by person.
 */
class LeadsVsOpportunities extends LeadReport
{
    public function code(): string
    {
        return 'R16';
    }

    public function title(): string
    {
        return 'Leads vs opportunities';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function description(): string
    {
        return 'Per person: leads created in the period, how many became opportunities, their value, and the value won so far.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'owner', 'label' => 'Owner'], ['key' => 'leads', 'label' => 'Leads', 'type' => 'number'],
            ['key' => 'converted', 'label' => 'Became opportunities', 'type' => 'number'], ['key' => 'conversion', 'label' => 'Conversion %', 'type' => 'percent'],
            ['key' => 'value', 'label' => 'Opportunity value', 'type' => 'money'], ['key' => 'won', 'label' => 'Won value', 'type' => 'money']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $leads = $this->leads($user, $f)->limit(20000)->get(['leads.id', 'owner_id', 'status', 'opportunity_id']);
        $opps = Opportunity::whereIn('id', $leads->pluck('opportunity_id')->filter())->get(['id', 'expected_value', 'stage'])->keyBy('id');
        $names = User::whereIn('id', $leads->pluck('owner_id')->filter())->pluck('name', 'id');

        $row = function (string $owner, $group) use ($opps) {
            $converted = $group->filter(fn ($l) => $l->status === LeadStatus::Converted && isset($opps[$l->opportunity_id]));
            $theirs = $converted->map(fn ($l) => $opps[$l->opportunity_id]);

            return ['owner' => $owner, 'leads' => $group->count(), 'converted' => $converted->count(), 'conversion' => Report::share($converted->count(), $group->count()),
                'value' => (float) $theirs->sum('expected_value'), 'won' => (float) $theirs->filter(fn ($o) => $o->stage->isWon())->sum('expected_value')];
        };
        $rows = $leads->groupBy(fn ($l) => $l->owner_id ?? 0)->map(fn ($g, $id) => $row($id ? ($names[$id] ?? '—') : 'Not assigned yet', $g))->sortByDesc('leads')->values()->all();

        return ['rows' => $rows, 'totals' => $row('Total', $leads)];
    }
}
