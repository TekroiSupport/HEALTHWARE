<?php

namespace App\Reports\Catalogue;

use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\OpportunityHistory;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\SapReport;

/**
 * R03: sales by model: booked and billed in SAP, advance prospects and lost in the CRM.
 */
class SalesByModel extends SapReport
{
    public function code(): string
    {
        return 'R03';
    }

    public function title(): string
    {
        return 'Sales by model';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function filters(): array
    {
        return ['period', 'principal', 'owner'];
    }

    public function description(): string
    {
        return 'Per item: booked (SAP sales orders) and billed (invoices less credit notes) in the period, net of GST; advance prospects (the live quotation of open opportunities at C, D, C3 or C4); and lost in the period.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'model', 'label' => 'Model'], ['key' => 'item', 'label' => 'Item code'],
            ['key' => 'bookedQty', 'label' => 'Booked qty', 'type' => 'number'], ['key' => 'booked', 'label' => 'Booked', 'type' => 'money'],
            ['key' => 'billedQty', 'label' => 'Billed qty', 'type' => 'number'], ['key' => 'billed', 'label' => 'Billed', 'type' => 'money'],
            ['key' => 'prospectQty', 'label' => 'Prospect qty', 'type' => 'number'], ['key' => 'prospect', 'label' => 'Advance prospects', 'type' => 'money'],
            ['key' => 'lostQty', 'label' => 'Lost qty', 'type' => 'number'], ['key' => 'lost', 'label' => 'Lost', 'type' => 'money']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $slp = $this->salesEmployees($user, $f);
            $firms = $this->firms($f);
            $rows = [];
            $add = function (array $lines, string $qtyKey, string $valueKey, float $sign = 1.0) use (&$rows) {
                foreach ($lines as $l) {
                    $rows[$l['item']] ??= ['model' => $l['name'], 'item' => $l['item'], 'bookedQty' => 0.0, 'booked' => 0.0, 'billedQty' => 0.0, 'billed' => 0.0,
                        'prospectQty' => 0.0, 'prospect' => 0.0, 'lostQty' => 0.0, 'lost' => 0.0];
                    $rows[$l['item']][$qtyKey] += $sign * $l['quantity'];
                    $rows[$l['item']][$valueKey] += $sign * $l['value'];
                }
            };
            $add($this->sap()->byItem('booked', $f->from, $f->to, $slp, $firms), 'bookedQty', 'booked');
            $add($this->sap()->byItem('billed', $f->from, $f->to, $slp, $firms), 'billedQty', 'billed');
            $add($this->sap()->byItem('credited', $f->from, $f->to, $slp, $firms), 'billedQty', 'billed', -1.0);

            // the CRM side: open opportunities in advanced stages, and those lost in the period
            $opps = $this->filterOpportunities(Opportunity::query()->visibleTo($user), $f);
            $live = fn ($ids) => QuoteVersion::whereIn('opportunity_id', $ids)->whereIn('status', [QuoteWorkflow::APPROVED, QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED, QuoteWorkflow::SUPERSEDED])
                ->with('lines')->orderByDesc('version')->get()->unique('opportunity_id')
                ->flatMap(fn ($v) => $v->lines->map(fn ($l) => ['item' => $l->item_code, 'name' => $l->name, 'quantity' => (float) $l->quantity, 'value' => (float) $l->net_total]))->all();
            $add($live((clone $opps)->whereIn('stage', ['C', 'D', 'C3', 'C4'])->select('opportunities.id')), 'prospectQty', 'prospect');
            $lostIds = OpportunityHistory::where('kind', 'stage')->where('to_stage', 'E')->whereIn('opportunity_id', (clone $opps)->select('opportunities.id'))
                ->whereBetween('created_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])->pluck('opportunity_id');
            $add($live($lostIds), 'lostQty', 'lost');

            $rows = collect($rows)->map(fn ($r) => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $r))->sortByDesc('billed')->values()->all();
            $totals = ['model' => count($rows).' items'];
            foreach (['bookedQty', 'booked', 'billedQty', 'billed', 'prospectQty', 'prospect', 'lostQty', 'lost'] as $k) {
                $totals[$k] = round(array_sum(array_column($rows, $k)), 2);
            }

            return ['rows' => $rows, 'totals' => $totals];
        });
    }
}
