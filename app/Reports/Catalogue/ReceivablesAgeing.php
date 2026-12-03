<?php

namespace App\Reports\Catalogue;

use App\Domain\Accounts\Ageing;
use App\Models\Account;
use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\SapReport;

/**
 * R24: AR due and ageing by customer.
 */
class ReceivablesAgeing extends SapReport
{
    public function code(): string
    {
        return 'R24';
    }

    public function title(): string
    {
        return 'AR due and ageing';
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
        return ['region', 'cluster', 'owner'];
    }

    public function description(): string
    {
        return 'Open invoice balances by customer today, aged by days past the due date. Customers are the accounts you see; national roles see every SAP customer.';
    }

    public function columns(User $user): array
    {
        $buckets = array_map(fn ($b, $i) => ['key' => "b{$i}", 'label' => $b, 'type' => 'money'], Ageing::BUCKETS, array_keys(Ageing::BUCKETS));

        return [['key' => 'customer', 'label' => 'Customer'], ['key' => 'outstanding', 'label' => 'Outstanding', 'type' => 'money'], ...$buckets,
            ['key' => 'oldest', 'label' => 'Oldest (days)', 'type' => 'number']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $invoices = collect($this->sap()->openInvoices($this->customers($user, $f)));
            $accounts = Account::whereIn('sap_card_code', $invoices->pluck('card')->unique())->pluck('id', 'sap_card_code');
            $today = now()->toDateString();
            $row = function (string $customer, $group, ?int $accountId = null) use ($today) {
                $s = Ageing::summary($group->all(), $today);
                $r = ['customer' => $customer, 'accountId' => $accountId, 'outstanding' => $s['total']];
                foreach (array_values($s['buckets']) as $i => $v) {
                    $r["b{$i}"] = $v;
                }

                return [...$r, 'oldest' => $s['oldestDays']];
            };
            $rows = $invoices->groupBy('card')->map(fn ($g, $card) => $row("{$g->first()['customer']} ({$card})", $g, $accounts[$card] ?? null))
                ->sortByDesc('outstanding')->values()->all();

            return ['rows' => $rows, 'totals' => [...$row(count($rows).' customers', $invoices), 'oldest' => null]];
        });
    }
}
