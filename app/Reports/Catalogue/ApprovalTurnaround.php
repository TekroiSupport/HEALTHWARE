<?php

namespace App\Reports\Catalogue;

use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R09: approvals pending and how long they take.
 */
class ApprovalTurnaround extends Report
{
    public function code(): string
    {
        return 'R09';
    }

    public function title(): string
    {
        return 'Approvals pending and turnaround';
    }

    public function access(): string
    {
        return 'TN';
    }

    public function group(): string
    {
        return 'Quotations and approvals';
    }

    public function description(): string
    {
        return 'Quotations submitted in the period, and every one still waiting: who it waits for, and hours from submission to the final decision.';
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'quote', 'label' => 'Quotation'], ['key' => 'account', 'label' => 'Account'], ['key' => 'owner', 'label' => 'Owner'],
            ['key' => 'submitted', 'label' => 'Submitted', 'type' => 'date'], ['key' => 'status', 'label' => 'Status'], ['key' => 'waitingFor', 'label' => 'Waiting for'],
            ['key' => 'hours', 'label' => 'Hours', 'type' => 'number'],
        ];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $opps = $this->filterOpportunities(Opportunity::query()->visibleTo($user), $f)->select('opportunities.id');
        $versions = QuoteVersion::query()->whereIn('opportunity_id', $opps)->whereNotNull('submitted_at')
            ->where(fn ($q) => $q->where('status', QuoteWorkflow::PENDING)->orWhereBetween('submitted_at', [$f->from.' 00:00:00', $f->to.' 23:59:59']))
            ->with(['opportunity.account', 'opportunity.owner', 'approvals' => fn ($q) => $q->whereIn('action', ['approve', 'reject', 'send_back'])])
            ->orderBy('submitted_at')->limit(3000)->get();

        $rows = $versions->map(function (QuoteVersion $v) {
            $pending = $v->status === QuoteWorkflow::PENDING;
            $decided = $pending ? null : $v->approvals->max('created_at');
            $hours = $v->submitted_at->diffInMinutes($decided ?? now()) / 60;

            return [
                'quote' => "{$v->quote_no} v{$v->version} · {$v->categoryLabel()}", 'quoteId' => $v->id, 'account' => $v->opportunity->account->name,
                'owner' => $v->opportunity->owner?->name, 'submitted' => $v->submitted_at->toDateString(), 'status' => $v->statusLabel(),
                'waitingFor' => $pending ? $v->pending_role?->label() : null, 'hours' => round($hours, 1), 'pending' => $pending,
            ];
        })->values();
        $decided = $rows->where('pending', false);

        return [
            'rows' => $rows->map(fn ($r) => array_diff_key($r, ['pending' => 1]))->all(),
            'totals' => ['quote' => $rows->where('pending', true)->count().' pending · '.$decided->count().' decided', 'hours' => $decided->isEmpty() ? null : round($decided->avg('hours'), 1)],
            'notes' => ['Hours of a pending quotation run to now. The total is the average of the decided ones.'],
        ];
    }
}
