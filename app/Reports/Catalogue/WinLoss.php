<?php

namespace App\Reports\Catalogue;

use App\Domain\Lookups\LookupList;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\OpportunityHistory;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R19: won and lost opportunities in the period.
 */
class WinLoss extends Report
{
    public function code(): string
    {
        return 'R19';
    }

    public function title(): string
    {
        return 'Win and loss analysis';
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
        return 'Opportunities won (F, or C5 for robotic) or lost (E) in the period, with the loss reason and competitor, and the win rate.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'date', 'label' => 'Closed', 'type' => 'date'], ['key' => 'result', 'label' => 'Result'], ['key' => 'opportunity', 'label' => 'Opportunity'],
            ['key' => 'account', 'label' => 'Account'], ['key' => 'principal', 'label' => 'Principal'], ['key' => 'owner', 'label' => 'Owner'],
            ['key' => 'value', 'label' => 'Value', 'type' => 'money'], ['key' => 'reason', 'label' => 'Loss reason'], ['key' => 'competitor', 'label' => 'Competitor']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $ids = $this->filterOpportunities(Opportunity::query()->visibleTo($user), $f)->select('opportunities.id');
        $closes = OpportunityHistory::where('kind', 'stage')->whereIn('to_stage', ['F', 'C5', 'E'])->whereIn('opportunity_id', $ids)
            ->whereBetween('created_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->with(['opportunity.account', 'opportunity.principal', 'opportunity.owner'])->orderByDesc('id')->limit(3000)->get()
            ->unique('opportunity_id');
        $reasons = array_column(Lookup::options(LookupList::LossReason), 'label', 'code');
        $competitors = array_column(Lookup::options(LookupList::Competitor), 'label', 'code');

        $rows = $closes->map(fn ($h) => [
            'date' => $h->created_at->toDateString(), 'result' => $h->to_stage === 'E' ? 'Lost' : 'Won', 'opportunity' => $h->opportunity->title, 'opportunityId' => $h->opportunity_id,
            'account' => $h->opportunity->account->name, 'principal' => $h->opportunity->principal->name, 'owner' => $h->opportunity->owner?->name,
            'value' => (float) $h->opportunity->expected_value,
            'reason' => $h->to_stage === 'E' ? ($reasons[$h->details['loss_reason'] ?? ''] ?? null) : null,
            'competitor' => $h->to_stage === 'E' ? ($competitors[$h->details['competitor'] ?? ''] ?? ($h->details['competitor'] ?? null)) : null,
        ])->values();
        $won = $rows->where('result', 'Won');

        return ['rows' => $rows->all(), 'totals' => [
            'result' => $won->count().' won · '.($rows->count() - $won->count()).' lost', 'value' => (float) $won->sum('value'),
        ], 'notes' => [sprintf('Win rate: %s by count, %s by value (won value in the total).',
            ($p = Report::share($won->count(), $rows->count())) === null ? '—' : $p.'%',
            ($v = Report::share((float) $won->sum('value'), (float) $rows->sum('value'))) === null ? '—' : $v.'%')]];
    }
}
