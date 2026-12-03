<?php

namespace App\Reports\Catalogue;

use App\Models\Opportunity;
use App\Models\OpportunityHistory;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R12: how each opportunity's BOM changed.
 */
class BomTracker extends Report
{
    public function code(): string
    {
        return 'R12';
    }

    public function title(): string
    {
        return 'Prospect BOM tracker';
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
        return 'Every BOM change in the period: the lines before and after, and who changed them.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'date', 'label' => 'Changed', 'type' => 'date'], ['key' => 'opportunity', 'label' => 'Opportunity'], ['key' => 'owner', 'label' => 'Owner'],
            ['key' => 'before', 'label' => 'Before'], ['key' => 'after', 'label' => 'After'], ['key' => 'by', 'label' => 'By']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $ids = $this->filterOpportunities(Opportunity::query()->visibleTo($user), $f)->select('opportunities.id');
        $lines = fn ($list) => implode('; ', array_map(fn ($l) => ((float) ($l[2] ?? 0)).' × '.trim(($l[1] ?? '') ?: ($l[0] ?? '')), $list ?? []));
        $rows = OpportunityHistory::where('kind', 'bom')->whereIn('opportunity_id', $ids)
            ->whereBetween('created_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->with(['opportunity:id,title,owner_id', 'opportunity.owner:id,name', 'by:id,name'])->orderByDesc('id')->limit(2000)->get()
            ->map(fn ($h) => ['date' => $h->created_at->toDateString(), 'opportunity' => $h->opportunity->title, 'opportunityId' => $h->opportunity_id,
                'owner' => $h->opportunity->owner?->name, 'before' => $lines($h->details['before'] ?? []), 'after' => $lines($h->details['after'] ?? []), 'by' => $h->by?->name])
            ->values()->all();

        return ['rows' => $rows, 'totals' => ['date' => count($rows).' changes']];
    }
}
