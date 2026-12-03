<?php

namespace App\Reports\Catalogue;

use App\Domain\Targets\Period;
use App\Models\Account;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Reports\SapReport;
use Illuminate\Support\Facades\DB;

/**
 * R14: the forecast frozen at the start of each month against what SAP billed that month.
 */
class ForecastVsActual extends SapReport
{
    public function code(): string
    {
        return 'R14';
    }

    public function title(): string
    {
        return 'Forecast vs actual';
    }

    public function access(): string
    {
        return 'TN';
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
        return 'Each line of the forecast frozen on the 1st of a month for that month, against what SAP billed the same customer for the same item in the month (invoices less credit notes, net of GST).';
    }

    public function columns(User $user): array
    {
        return [['key' => 'month', 'label' => 'Month'], ['key' => 'document', 'label' => 'Document'], ['key' => 'account', 'label' => 'Account'], ['key' => 'item', 'label' => 'Item'],
            ['key' => 'status', 'label' => 'Forecast status'], ['key' => 'forecastQty', 'label' => 'Forecast qty', 'type' => 'number'],
            ['key' => 'forecast', 'label' => 'Forecast', 'type' => 'money'], ['key' => 'actualQty', 'label' => 'Billed qty', 'type' => 'number'], ['key' => 'actual', 'label' => 'Billed', 'type' => 'money']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $scope = $user->dataScope();
            $months = Period::months($f->period) ?? [];
            $lines = DB::table('forecast_snapshots')->where('company', $user->company)->whereIn('taken_for', $months)->whereColumn('forecast_month', 'taken_for')
                ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('owner_id', $scope->ownerIds))
                ->when($f->ownerId, fn ($q) => $q->where('owner_id', $f->ownerId))
                ->when($f->principalId, fn ($q) => $q->where('principal_id', $f->principalId))
                ->orderBy('forecast_month')->limit(20000)->get();
            if ($lines->isEmpty()) {
                return ['rows' => [], 'notes' => ['No forecast was frozen for this period (crm:forecast-snapshot runs on the 1st of each month).']];
            }
            $accounts = Account::whereIn('id', $lines->pluck('account_id')->unique())->get(['id', 'name', 'sap_card_code'])->keyBy('id');
            $cards = $accounts->pluck('sap_card_code')->filter()->unique()->values()->all();
            $billed = [];
            foreach ($months as $m) {
                [$from, $to] = Period::dates($m);
                foreach (['billed' => 1, 'credited' => -1] as $kind => $sign) {
                    foreach ($this->sap()->byItem($kind, $from, $to, null, null, $cards) as $b) {
                        $billed[$m][$b['card']][$b['item']]['q'] = ($billed[$m][$b['card']][$b['item']]['q'] ?? 0) + $sign * $b['quantity'];
                        $billed[$m][$b['card']][$b['item']]['v'] = ($billed[$m][$b['card']][$b['item']]['v'] ?? 0) + $sign * $b['value'];
                    }
                }
            }

            $rows = $lines->map(function ($l) use ($accounts, $billed) {
                $card = $accounts[$l->account_id]->sap_card_code ?? null;
                $actual = $card === null ? null : ($billed[$l->forecast_month][$card][$l->item_code] ?? ['q' => 0, 'v' => 0]);

                return ['month' => Period::label($l->forecast_month), 'document' => $l->document, 'opportunityId' => $l->opportunity_id,
                    'account' => $accounts[$l->account_id]->name ?? '—', 'item' => "{$l->item_name} · {$l->item_code}", 'status' => $l->status,
                    'forecastQty' => (float) $l->quantity, 'forecast' => (float) $l->value,
                    'actualQty' => $actual === null ? null : (float) $actual['q'], 'actual' => $actual === null ? null : round((float) $actual['v'], 2)];
            })->values();

            return ['rows' => $rows->all(), 'totals' => ['month' => $rows->count().' lines', 'forecast' => (float) $rows->sum('forecast'), 'actual' => round((float) $rows->sum('actual'), 2)],
                'notes' => [sprintf('Billed against forecast: %s.', ($p = Report::share((float) $rows->sum('actual'), (float) $rows->sum('forecast'))) === null ? '—' : $p.'%'),
                    'An account with no SAP code shows no billed figure.']];
        });
    }
}
