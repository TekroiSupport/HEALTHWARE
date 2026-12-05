<?php

namespace App\Reports\Catalogue;

use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\QuoteLine;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R08: lines approved below MSP.
 */
class MspDeviation extends Report
{
    public function code(): string
    {
        return 'R08';
    }

    public function title(): string
    {
        return 'MSP deviation';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Quotations and approvals';
    }

    public function description(): string
    {
        return 'Quotation lines approved below MSP in the period, with the reason and who approved.';
    }

    public function columns(User $user): array
    {
        return array_values(array_filter([
            ['key' => 'approvedOn', 'label' => 'Approved', 'type' => 'date'], ['key' => 'quote', 'label' => 'Quotation'], ['key' => 'account', 'label' => 'Account'],
            ['key' => 'owner', 'label' => 'Owner'], ['key' => 'item', 'label' => 'Item'], ['key' => 'quantity', 'label' => 'Qty', 'type' => 'number'],
            // MSP itself only for the roles that see it [D3]; the others see how far below it a line went
            $user->role->seesMsp() ? ['key' => 'msp', 'label' => 'MSP', 'type' => 'money'] : null,
            ['key' => 'net', 'label' => 'Net unit', 'type' => 'money'],
            ['key' => 'below', 'label' => '% below MSP', 'type' => 'percent'], ['key' => 'reason', 'label' => 'Reason'], ['key' => 'approver', 'label' => 'Approved by'],
        ]));
    }

    public function run(User $user, ReportFilters $f): array
    {
        $opps = $this->filterOpportunities(Opportunity::query()->visibleTo($user), $f)->select('opportunities.id');
        $lines = QuoteLine::query()->where('below_msp_percent', '>', 0)
            ->whereHas('version', fn ($q) => $q->whereIn('opportunity_id', $opps)
                ->whereIn('status', [QuoteWorkflow::APPROVED, QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED, QuoteWorkflow::SUPERSEDED])
                ->whereBetween('approved_at', [$f->from.' 00:00:00', $f->to.' 23:59:59']))
            ->with(['version.opportunity.account', 'version.opportunity.owner', 'version.approvals' => fn ($q) => $q->where('action', 'approve')->with('by:id,name')])
            ->limit(3000)->get();

        $rows = $lines->map(fn (QuoteLine $l) => array_filter([
            'approvedOn' => $l->version->approved_at?->toDateString(), 'quote' => "{$l->version->quote_no} v{$l->version->version}", 'quoteId' => $l->version->id,
            'account' => $l->version->opportunity->account->name, 'owner' => $l->version->opportunity->owner?->name,
            'item' => $l->name, 'quantity' => (float) $l->quantity, 'msp' => $l->msp === null || ! $user->role->seesMsp() ? null : (float) $l->msp, 'net' => (float) $l->net_unit,
            'below' => (float) $l->below_msp_percent, 'reason' => $l->msp_reason,
            'approver' => $l->version->approvals->sortByDesc('id')->map(fn ($a) => $a->by?->name.' ('.$a->step_role.')')->first(),
        ], fn ($v, $k) => $k !== 'msp' || $user->role->seesMsp(), ARRAY_FILTER_USE_BOTH))->sortByDesc('below')->values()->all();

        return ['rows' => $rows, 'totals' => ['quote' => count($rows).' lines', 'below' => $rows === [] ? null : round(array_sum(array_column($rows, 'below')) / count($rows), 1)],
            'notes' => ['The % below MSP total is the average of the lines.']];
    }
}
