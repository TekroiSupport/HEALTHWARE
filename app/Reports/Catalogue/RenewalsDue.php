<?php

namespace App\Reports\Catalogue;

use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\SapReport;
use Carbon\CarbonImmutable;

/**
 * R27: warranty and AMC renewals due in the period.
 */
class RenewalsDue extends SapReport
{
    public function code(): string
    {
        return 'R27';
    }

    public function title(): string
    {
        return 'AMC and warranty renewals due';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Service';
    }

    public function filters(): array
    {
        return ['period', 'region', 'cluster', 'owner'];
    }

    public function description(): string
    {
        return 'Units whose warranty or AMC ends in the period, from SAP\'s equipment cards: what ends, when, and the days left.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'ends', 'label' => 'Ends', 'type' => 'date'], ['key' => 'what', 'label' => 'Renewal'], ['key' => 'customer', 'label' => 'Customer'],
            ['key' => 'item', 'label' => 'Item'], ['key' => 'serial', 'label' => 'Serial'], ['key' => 'daysLeft', 'label' => 'Days left', 'type' => 'number']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $today = CarbonImmutable::today();
            $rows = [];
            foreach ($this->sap()->equipment($this->customers($user, $f), 20000) as $c) {
                foreach (['Warranty' => $c['warrantyEnd'], 'AMC' => $c['contractEnd']] as $what => $ends) {
                    if ($ends !== null && $ends >= $f->from && $ends <= $f->to) {
                        $rows[] = ['ends' => $ends, 'what' => $what, 'customer' => "{$c['customer']} ({$c['card']})", 'item' => trim("{$c['name']} · {$c['item']}", ' ·'),
                            'serial' => $c['serial'], 'daysLeft' => (int) $today->diffInDays(CarbonImmutable::parse($ends), false)];
                    }
                }
            }
            usort($rows, fn ($a, $b) => strcmp($a['ends'], $b['ends']));

            return ['rows' => $rows, 'totals' => ['ends' => count($rows).' renewals']];
        });
    }
}
