<?php

namespace App\Reports\Catalogue;

use App\Domain\Demos\DemoFlow;
use App\Models\Demo;
use App\Models\Opportunity;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R20: demos scheduled and done, feedback, demo to order.
 */
class Demos extends Report
{
    public function code(): string
    {
        return 'R20';
    }

    public function title(): string
    {
        return 'Demos';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Activity';
    }

    public function description(): string
    {
        return 'Demos starting in the period: unit model, status, feedback score, and whether the opportunity has ordered since.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'starts', 'label' => 'Starts', 'type' => 'date'], ['key' => 'demo', 'label' => 'Demo'], ['key' => 'account', 'label' => 'Account'],
            ['key' => 'model', 'label' => 'Model'], ['key' => 'requestedBy', 'label' => 'Requested by'], ['key' => 'status', 'label' => 'Status'],
            ['key' => 'score', 'label' => 'Feedback', 'type' => 'number'], ['key' => 'ordered', 'label' => 'Ordered']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $opps = $this->filterOpportunities(Opportunity::query()->visibleTo($user), $f)->select('opportunities.id');
        $demos = Demo::query()->visibleTo($user)->whereIn('opportunity_id', $opps)->whereBetween('starts_on', [$f->from, $f->to])
            ->whereNotIn('status', [DemoFlow::REJECTED, DemoFlow::CANCELLED])
            ->with(['account:id,name', 'unit:id,model', 'requester:id,name', 'opportunity:id,stage'])->orderBy('starts_on')->limit(3000)->get();
        $done = [DemoFlow::RETURNED, DemoFlow::FEEDBACK_DONE, DemoFlow::CLOSED];

        $rows = $demos->map(fn (Demo $d) => ['starts' => $d->starts_on->toDateString(), 'demo' => $d->demo_no ?? "#{$d->id}", 'demoId' => $d->id,
            'account' => $d->account->name, 'model' => $d->unit->model, 'requestedBy' => $d->requester?->name, 'status' => DemoFlow::label($d->status),
            'score' => $d->feedback_score === null ? null : (float) $d->feedback_score, 'ordered' => $d->opportunity->stage->isWon() ? 'Yes' : 'No',
            'done' => in_array($d->status, $done, true)])->values();
        $held = $rows->where('done', true);

        return ['rows' => $rows->map(fn ($r) => array_diff_key($r, ['done' => 1]))->all(),
            'totals' => ['demo' => $rows->count().' scheduled · '.$held->count().' done', 'score' => $held->whereNotNull('score')->avg('score') === null ? null : round($held->whereNotNull('score')->avg('score'), 1),
                'ordered' => $held->where('ordered', 'Yes')->count().' ordered'],
            'notes' => ['Demo to order: '.(($p = Report::share($held->where('ordered', 'Yes')->count(), $held->count())) === null ? '—' : $p.'%').' of the demos done.']];
    }
}
