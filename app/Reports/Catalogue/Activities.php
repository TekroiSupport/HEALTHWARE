<?php

namespace App\Reports\Catalogue;

use App\Domain\Activities\ActivityRules;
use App\Models\Activity;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R22: activities planned against done, and what is overdue.
 */
class Activities extends Report
{
    public function code(): string
    {
        return 'R22';
    }

    public function title(): string
    {
        return 'Activity report';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Activity';
    }

    public function filters(): array
    {
        return ['period', 'owner'];
    }

    public function description(): string
    {
        return 'Per person: activities due in the period, completed, rescheduled, cancelled, and those still planned after their date (overdue).';
    }

    public function columns(User $user): array
    {
        return [['key' => 'owner', 'label' => 'Owner'], ['key' => 'planned', 'label' => 'Due in period', 'type' => 'number'],
            ['key' => 'completed', 'label' => 'Completed', 'type' => 'number'], ['key' => 'rescheduled', 'label' => 'Rescheduled', 'type' => 'number'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'type' => 'number'], ['key' => 'overdue', 'label' => 'Overdue', 'type' => 'number'],
            ['key' => 'done', 'label' => 'Done %', 'type' => 'percent']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $acts = Activity::query()->visibleTo($user)->whereBetween('starts_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->when($f->ownerId, fn ($q) => $q->where('activities.owner_id', $f->ownerId))->limit(50000)->get(['activities.id', 'owner_id', 'status', 'starts_at']);
        $names = User::whereIn('id', $acts->pluck('owner_id')->unique())->pluck('name', 'id');
        $row = function (string $owner, $g) {
            $completed = $g->where('status', ActivityRules::COMPLETED)->count();

            return ['owner' => $owner, 'planned' => $g->count(), 'completed' => $completed, 'rescheduled' => $g->where('status', ActivityRules::RESCHEDULED)->count(),
                'cancelled' => $g->where('status', ActivityRules::CANCELLED)->count(),
                'overdue' => $g->filter(fn ($a) => $a->status === ActivityRules::PLANNED && $a->starts_at->lt(today()))->count(),
                'done' => Report::share($completed, $g->count())];
        };
        $rows = $acts->groupBy('owner_id')->map(fn ($g, $id) => $row($names[$id] ?? '—', $g))->sortByDesc('planned')->values()->all();

        return ['rows' => $rows, 'totals' => $row('Total', $acts)];
    }
}
