<?php

namespace App\Reports\Catalogue;

use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;

/**
 * R06: open quotations at PI level, with GM for the NSM.
 */
class OpenProformas extends Report
{
    public function code(): string
    {
        return 'R06';
    }

    public function title(): string
    {
        return 'Open quotations at PI level';
    }

    public function access(): string
    {
        return 'TN';
    }

    public function group(): string
    {
        return 'Quotations and approvals';
    }

    public function filters(): array
    {
        return ['region', 'cluster', 'principal', 'owner'];
    }

    public function description(): string
    {
        return 'Approved or issued Proforma Invoices of open opportunities, not yet accepted with a PO. As of today.';
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'quote', 'label' => 'PI'], ['key' => 'opportunity', 'label' => 'Opportunity'], ['key' => 'account', 'label' => 'Account'],
            ['key' => 'principal', 'label' => 'Principal'], ['key' => 'owner', 'label' => 'Owner'], ['key' => 'status', 'label' => 'Status'],
            ['key' => 'validUntil', 'label' => 'Valid until', 'type' => 'date'], ['key' => 'value', 'label' => 'Value', 'type' => 'money'],
            ...($this->seesGm($user) ? [['key' => 'gm', 'label' => 'GM', 'type' => 'money'], ['key' => 'gmPercent', 'label' => 'GM %', 'type' => 'percent']] : []),
        ];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return self::rowsFor($this, $user, $f, fn ($q) => $q->where('category', 'PI')->whereIn('status', [QuoteWorkflow::APPROVED, QuoteWorkflow::ISSUED]));
    }

    /**
     * Rows of quotation versions, one per opportunity (the latest), with GM for the NSM.
     *
     * @param  callable(Builder<QuoteVersion>): mixed  $which
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public static function rowsFor(Report $report, User $user, ReportFilters $f, callable $which): array
    {
        $opps = $report->filterOpportunities(Opportunity::query()->visibleTo($user)->whereNotIn('stage', ['E', 'F', 'C5']), $f);
        $q = QuoteVersion::query()->whereIn('opportunity_id', $opps->select('opportunities.id'))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()->toDateString()));
        $which($q);
        $versions = $q->with(['opportunity.account', 'opportunity.principal', 'opportunity.owner', 'lines'])->orderByDesc('version')->limit(2000)->get()
            ->unique('opportunity_id');
        $gm = $report->seesGm($user);

        $rows = $versions->map(function (QuoteVersion $v) use ($gm) {
            $net = (float) $v->total_net;
            $margin = $v->lines->sum(fn ($l) => $l->cost === null ? 0 : (float) $l->net_total - (float) $l->cost * (float) $l->quantity);

            return [
                'quote' => "{$v->quote_no} v{$v->version} · {$v->categoryLabel()}", 'quoteId' => $v->id,
                'opportunity' => $v->opportunity->title, 'opportunityId' => $v->opportunity_id, 'account' => $v->opportunity->account->name,
                'principal' => $v->opportunity->principal->name, 'owner' => $v->opportunity->owner?->name, 'status' => $v->statusLabel(),
                'validUntil' => $v->valid_until?->toDateString(), 'value' => $net,
                ...($gm ? ['gm' => round($margin, 2), 'gmPercent' => Report::share($margin, $net)] : []),
            ];
        })->sortByDesc('value')->values()->all();
        $value = array_sum(array_column($rows, 'value'));

        return ['rows' => $rows, 'totals' => ['quote' => count($rows).' open', 'value' => $value,
            ...($gm ? ['gm' => array_sum(array_column($rows, 'gm')), 'gmPercent' => Report::share(array_sum(array_column($rows, 'gm')), $value)] : [])]];
    }
}
