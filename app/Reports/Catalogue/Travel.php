<?php

namespace App\Reports\Catalogue;

use App\Domain\Visits\VisitRules;
use App\Models\Activity;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R23: travel from the visit log [D12], with the day's plan vs actual visits.
 */
class Travel extends Report
{
    public function code(): string
    {
        return 'R23';
    }

    public function title(): string
    {
        return 'Total travel expenditure';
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
        return 'Per person and day: visits planned, visited, missed and unplanned, and the distance between the day\'s check-ins with location, in a straight line and in time order. The trip to the first visit is not counted.';
    }

    public function columns(User $user): array
    {
        $cols = [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'owner', 'label' => 'Person'],
            ['key' => 'planned', 'label' => 'Planned', 'type' => 'number'], ['key' => 'visited', 'label' => 'Visited', 'type' => 'number'],
            ['key' => 'missed', 'label' => 'Missed', 'type' => 'number'], ['key' => 'unplanned', 'label' => 'Unplanned', 'type' => 'number'],
            ['key' => 'checkIns', 'label' => 'Check-ins', 'type' => 'number'], ['key' => 'withLocation', 'label' => 'With location', 'type' => 'number'],
            ['key' => 'km', 'label' => 'Km', 'type' => 'number']];
        if (config('crm.travel_rate_per_km') !== null) {
            $cols[] = ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'];
        }

        return $cols;
    }

    public function run(User $user, ReportFilters $f): array
    {
        $scope = $user->dataScope();
        $rate = config('crm.travel_rate_per_km');
        $acts = Activity::where('activities.company', $user->company)
            ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('activities.owner_id', $scope->ownerIds))
            ->when($f->ownerId, fn ($q) => $q->where('activities.owner_id', $f->ownerId))
            ->whereBetween('starts_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->where(fn ($q) => $q->whereNotNull('visit_plan_id')->orWhereNotNull('unplanned_reason')->orWhereNotNull('checked_in_at'))
            ->orderBy('starts_at')->limit(50000)
            ->get(['id', 'owner_id', 'status', 'starts_at', 'visit_plan_id', 'unplanned_reason', 'checked_in_at', 'check_in_method', 'check_in_lat', 'check_in_lng']);
        $names = User::whereIn('id', $acts->pluck('owner_id')->unique())->pluck('name', 'id');
        $today = now()->toDateString();

        $rows = $acts->groupBy(fn (Activity $a) => $a->owner_id.'|'.$a->starts_at->toDateString())->map(function ($g, $key) use ($names, $today, $rate) {
            [$owner, $date] = explode('|', $key);
            $visits = $g->filter(fn (Activity $a) => $a->visit_plan_id !== null || $a->unplanned_reason !== null)
                ->map(fn (Activity $a) => ['planned' => $a->visit_plan_id !== null, 'status' => $a->status, 'checked_in' => $a->checked_in_at !== null, 'date' => $date])->values()->all();
            $pva = VisitRules::planVsActual($visits, $today);
            $checkIns = $g->filter(fn (Activity $a) => $a->checked_in_at !== null)->sortBy('checked_in_at')->values();
            $km = VisitRules::dayKm($checkIns->map(fn (Activity $a) => ['lat' => $a->check_in_lat === null ? null : (float) $a->check_in_lat, 'lng' => $a->check_in_lng === null ? null : (float) $a->check_in_lng])->all());

            return ['date' => $date, 'owner' => $names[(int) $owner] ?? '—', 'planned' => $pva['planned'], 'visited' => $pva['visited'], 'missed' => $pva['missed'],
                'unplanned' => $pva['unplanned'], 'checkIns' => $checkIns->count(), 'withLocation' => $checkIns->where('check_in_method', VisitRules::GPS)->count(),
                'km' => $km, 'amount' => VisitRules::travelAmount($km, $rate)];
        })->sortBy([['date', 'asc'], ['owner', 'asc']])->values()->all();

        $sum = fn (string $k) => array_sum(array_column($rows, $k));
        $totals = ['date' => null, 'owner' => 'Total'];
        foreach (['planned', 'visited', 'missed', 'unplanned', 'checkIns', 'withLocation'] as $k) {
            $totals[$k] = $sum($k);
        }
        $totals['km'] = round($sum('km'), 1);
        $totals['amount'] = VisitRules::travelAmount($totals['km'], $rate);

        $notes = [];
        if ($rate === null) {
            $notes[] = 'No rate per km is set, so only the distance is shown [D12].';
        }
        if ($totals['checkIns'] > $totals['withLocation']) {
            $n = $totals['checkIns'] - $totals['withLocation'];
            $notes[] = $n === 1 ? '1 check-in had no location and adds no distance.' : "{$n} check-ins had no location and add no distance.";
        }

        return ['rows' => $rows, 'totals' => $totals, 'notes' => $notes];
    }
}
