<?php

namespace App\Reports\Catalogue;

use App\Domain\Tenders\TenderRules;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Tender;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * T01: tender win rate (docs/SPEC.md section 23.4 and the prototype's report tab), per person:
 * tenders closed in the period, won and lost, win rate by count and value, no-go, and still open.
 */
class TenderWinRate extends Report
{
    public function code(): string
    {
        return 'T01';
    }

    public function title(): string
    {
        return 'Tender win rate';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Pipeline';
    }

    public function filters(): array
    {
        return ['period', 'region', 'cluster', 'principal', 'owner'];
    }

    public function description(): string
    {
        return 'Per person: tenders won and lost in the period (by result date), win rate by count and by estimated value, no-go decisions, and tenders open now.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'owner', 'label' => 'Owner'], ['key' => 'won', 'label' => 'Won', 'type' => 'number'], ['key' => 'lost', 'label' => 'Lost', 'type' => 'number'],
            ['key' => 'rate', 'label' => 'Win rate', 'type' => 'percent'], ['key' => 'wonValue', 'label' => 'Won value', 'type' => 'money'],
            ['key' => 'valueRate', 'label' => 'Win rate by value', 'type' => 'percent'], ['key' => 'noGo', 'label' => 'No-go', 'type' => 'number'],
            ['key' => 'open', 'label' => 'Open now', 'type' => 'number']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $q = Tender::query()->visibleTo($user)
            ->when($f->ownerId, fn ($q) => $q->where('tenders.owner_id', $f->ownerId))
            ->when($f->principalId, fn ($q) => $q->where('tenders.principal_id', $f->principalId))
            ->when($f->clusterId, fn ($q) => $q->whereIn('tenders.account_id', Account::where('cluster_id', $f->clusterId)->select('id')))
            ->when($f->regionId && ! $f->clusterId, fn ($q) => $q->whereIn('tenders.account_id', Account::whereIn('cluster_id', Cluster::where('region_id', $f->regionId)->select('id'))->select('id')))
            ->where(fn ($w) => $w->whereIn('stage', TenderRules::OPEN)->orWhereBetween('closed_on', [$f->from, $f->to]))
            ->limit(20000)->get(['tenders.id', 'owner_id', 'stage', 'estimated_value']);
        $names = User::whereIn('id', $q->pluck('owner_id')->unique())->pluck('name', 'id');
        $row = fn (string $owner, $g) => ['owner' => $owner, ...array_diff_key(TenderRules::winRate($g->map(fn ($t) => ['stage' => $t->stage, 'value' => (float) $t->estimated_value])->all()), ['decided' => 1])];
        $rows = $q->groupBy('owner_id')->map(fn ($g, $id) => $row($names[$id] ?? '—', $g))->sortByDesc('won')->values()->all();

        return ['rows' => $rows, 'totals' => $row('Total', $q)];
    }
}
