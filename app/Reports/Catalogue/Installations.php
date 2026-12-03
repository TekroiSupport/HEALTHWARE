<?php

namespace App\Reports\Catalogue;

use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\SapReport;
use Carbon\CarbonImmutable;

/**
 * R26: installations by customer: age, warranty and AMC, from SAP's equipment cards.
 */
class Installations extends SapReport
{
    public function code(): string
    {
        return 'R26';
    }

    public function title(): string
    {
        return 'Installations by customer';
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
        return ['region', 'cluster', 'owner'];
    }

    public function description(): string
    {
        return 'Active equipment cards in SAP: customer, item, serial, delivery and age, installed, warranty and AMC end. National roles see every customer.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'customer', 'label' => 'Customer'], ['key' => 'item', 'label' => 'Item'], ['key' => 'serial', 'label' => 'Serial'],
            ['key' => 'delivered', 'label' => 'Delivered', 'type' => 'date'], ['key' => 'age', 'label' => 'Age (years)', 'type' => 'number'],
            ['key' => 'installed', 'label' => 'Installed'], ['key' => 'warranty', 'label' => 'Warranty ends', 'type' => 'date'],
            ['key' => 'amc', 'label' => 'AMC ends', 'type' => 'date'], ['key' => 'endUser', 'label' => 'End user']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        return $this->guarded(function () use ($user, $f) {
            $today = CarbonImmutable::today();
            $cards = $this->sap()->equipment($this->customers($user, $f));
            $rows = array_map(fn ($c) => ['customer' => "{$c['customer']} ({$c['card']})", 'item' => trim("{$c['name']} · {$c['item']}", ' ·'), 'serial' => $c['serial'],
                'delivered' => $c['delivered'], 'age' => $c['delivered'] === null ? null : round(CarbonImmutable::parse($c['delivered'])->diffInDays($today) / 365.25, 1),
                'installed' => $c['installed'] ? 'Yes' : 'No', 'warranty' => $c['warrantyEnd'], 'amc' => $c['contractEnd'], 'endUser' => $c['endUser'] !== $c['customer'] ? $c['endUser'] : null], $cards);
            $noWarranty = count(array_filter($rows, fn ($r) => $r['warranty'] === null));

            return ['rows' => $rows, 'totals' => ['customer' => count($rows).' units'],
                'notes' => array_filter([count($rows) >= 5000 ? 'Only the first 5,000 units are shown: filter by area or person.' : null,
                    $noWarranty > 0 ? $noWarranty.($noWarranty === 1 ? ' unit has' : ' units have').' no warranty end date in SAP.' : null])];
        });
    }
}
