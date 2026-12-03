<?php

namespace App\Reports\Catalogue;

use App\Models\Opportunity;
use App\Models\OpportunityHistory;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R10: the A to F pipeline by person, and what moved in the period.
 */
class ProspectStaging extends Report
{
    public function code(): string
    {
        return 'R10';
    }

    public function title(): string
    {
        return 'Prospect staging A to F';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Pipeline';
    }

    public function description(): string
    {
        return 'Open opportunities by stage today (count and value), weighted value, and the moves, wins and losses in the period. Standard pipeline; robotic deals are in R11.';
    }

    public function columns(User $user): array
    {
        $stages = [];
        foreach (['A', 'B', 'C', 'D'] as $s) {
            $stages[] = ['key' => "n{$s}", 'label' => $s, 'type' => 'number'];
        }

        return [['key' => 'owner', 'label' => 'Owner'], ...$stages, ['key' => 'open', 'label' => 'Open value', 'type' => 'money'],
            ['key' => 'weighted', 'label' => 'Weighted', 'type' => 'money'], ['key' => 'moves', 'label' => 'Moves in period', 'type' => 'number'],
            ['key' => 'won', 'label' => 'Won in period', 'type' => 'number'], ['key' => 'lost', 'label' => 'Lost in period', 'type' => 'number']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $base = $this->filterOpportunities(Opportunity::query()->visibleTo($user)->where('pipeline', 'standard'), $f);
        $open = (clone $base)->whereIn('stage', ['A', 'B', 'C', 'D'])->with('owner:id,name')->limit(5000)->get();
        $moves = OpportunityHistory::where('kind', 'stage')->whereIn('opportunity_id', (clone $base)->select('opportunities.id'))
            ->whereBetween('created_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])->with('opportunity:id,owner_id')->get();
        $owners = $open->pluck('owner_id')->merge($moves->pluck('opportunity.owner_id'))->unique()->filter();
        $names = User::whereIn('id', $owners)->pluck('name', 'id');

        $rows = $owners->map(function ($id) use ($open, $moves, $names) {
            $mine = $open->where('owner_id', $id);
            $theirMoves = $moves->filter(fn ($m) => $m->opportunity?->owner_id === $id);
            $row = ['owner' => $names[$id] ?? '—'];
            foreach (['A', 'B', 'C', 'D'] as $s) {
                $row["n{$s}"] = $mine->filter(fn ($o) => $o->stage->value === $s)->count();
            }

            return [...$row, 'open' => (float) $mine->sum('expected_value'), 'weighted' => round($mine->sum(fn ($o) => $o->weightedValue()), 2),
                'moves' => $theirMoves->count(), 'won' => $theirMoves->where('to_stage', 'F')->count(), 'lost' => $theirMoves->where('to_stage', 'E')->count()];
        })->sortByDesc('open')->values()->all();

        $totals = ['owner' => 'Total'];
        foreach (array_slice($this->columns($user), 1) as $c) {
            $totals[$c['key']] = array_sum(array_column($rows, $c['key']));
        }

        return ['rows' => $rows, 'totals' => $totals];
    }
}
