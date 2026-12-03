<?php

namespace App\Domain\Identity;

/**
 * The web menu for each role, as in the accepted prototype (docs/SPEC.md section 23.1).
 *
 * Pure: it maps a role to menu entries and knows nothing about the user or the
 * database. Each entry is [key, label]; the key is the route name prefix the
 * module registers when it is built. A module that is not built yet keeps its
 * entry, and the layout shows it as "Coming soon".
 *
 * "Orders" (customer PO to sales order, section 13) is not in the prototype: it sits after
 * Quotations, and Finance decides customer creation and credit holds there.
 *
 * Admin has Universe too (not in the prototype's Admin menu): Admin sets its fit rules (section 23.2).
 */
final class Navigation
{
    /** @var array<string, string> */
    private const LABELS = [
        'home' => 'Home',
        'leads' => 'Leads',
        'universe' => 'Universe',
        'accounts' => 'Accounts',
        'doctors' => 'Doctors',
        'opportunities' => 'Opportunities',
        'quotations' => 'Quotations',
        'orders' => 'Orders',
        'approvals' => 'Approvals',
        'demos' => 'Demos',
        'toumai' => 'Toumai programme',
        'tenders' => 'Tenders',
        'events' => 'Events',
        'visit-plans' => 'Visit plans',
        'forecast' => 'Forecast',
        'targets' => 'Targets',
        'dealer-orders' => 'Dealer orders',
        'serials' => 'Serial traceability',
        'library' => 'Library',
        'reports' => 'Reports',
        'dealer-home' => 'Dealer home',
        'price-list' => 'Price list',
        'dealer-pos' => 'Orders & end-user POs',
        'secondary-sales' => 'Secondary sales',
        'dealer-leads' => 'Leads to Healthware',
        'service-requests' => 'Service requests',
        'admin' => 'Admin',
        'dealer-order-approvals' => 'Dealer order approvals',
        'clinical-desk' => 'My clinical desk',
        'clinical-demos' => 'Demos & units',
        'clinical-visit-plans' => 'Clinical visit plans',
        'not-yet-posted' => 'Not yet posted',
    ];

    /** Labels the phone's bottom tabs use where they differ from the menu, as in the prototype. */
    private const TAB_LABELS = ['today' => 'Today', 'opportunities' => 'Pipeline', 'clinical-desk' => 'Desk', 'clinical-demos' => 'Demos', 'dealer-home' => 'Home'];

    private const SALES = [
        'home', 'leads', 'universe', 'accounts', 'doctors', 'opportunities', 'quotations',
        'orders', 'approvals', 'demos', 'toumai', 'tenders', 'events', 'visit-plans', 'forecast',
        'targets', 'serials', 'library', 'reports',
    ];

    /**
     * @return list<array{key: string, label: string}>
     */
    public static function for(Role $role): array
    {
        $keys = match ($role) {
            Role::Exec, Role::Marketing => self::SALES,
            Role::Rm, Role::Nsm => self::withDealerOrders(self::SALES),
            Role::Support, Role::Finance, Role::Purchase => [...self::withDealerOrders(self::SALES), 'not-yet-posted'],
            Role::Dealer => [
                'dealer-home', 'price-list', 'dealer-pos', 'secondary-sales', 'serials',
                'dealer-leads', 'service-requests', 'library',
            ],
            Role::Admin => ['admin', 'universe', 'dealer-order-approvals', 'serials', 'reports', 'library', 'not-yet-posted'],
            Role::ClinicalApps => [
                'clinical-desk', 'clinical-demos', 'clinical-visit-plans', 'toumai', 'accounts', 'doctors', 'library',
            ],
            Role::DemoApprover, Role::Warehouse, Role::Regulatory => [
                'home', 'demos', 'serials', 'library',
            ],
        };

        return array_map(fn (string $key) => ['key' => $key, 'label' => self::LABELS[$key]], $keys);
    }

    /**
     * The field app's bottom tabs on a phone (prototype mobile.html); "More" opens the full menu.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function tabs(Role $role): array
    {
        $keys = match ($role) {
            Role::Exec, Role::Rm, Role::Nsm, Role::Marketing, Role::Support, Role::Finance, Role::Purchase => ['today', 'accounts', 'opportunities', 'demos'],
            Role::ClinicalApps => ['clinical-desk', 'clinical-demos', 'accounts', 'library'],
            Role::Dealer => ['dealer-home', 'library'],
            Role::DemoApprover, Role::Warehouse, Role::Regulatory => ['today', 'demos', 'serials'],
            Role::Admin => [],
        };

        return array_map(fn (string $key) => ['key' => $key, 'label' => self::TAB_LABELS[$key] ?? self::LABELS[$key]], $keys);
    }

    /**
     * The menu label for a key, or null when the key is not a menu entry.
     */
    public static function label(string $key): ?string
    {
        return self::LABELS[$key] ?? null;
    }

    /**
     * Dealer orders sit after Targets, as in the prototype.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function withDealerOrders(array $keys): array
    {
        $at = array_search('targets', $keys, true) + 1;

        return [...array_slice($keys, 0, $at), 'dealer-orders', ...array_slice($keys, $at)];
    }
}
