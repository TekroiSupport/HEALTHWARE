<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Navigation;
use App\Domain\Identity\Role;
use PHPUnit\Framework\TestCase;

class NavigationTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function labels(Role $role): array
    {
        return array_column(Navigation::for($role), 'label');
    }

    public function test_sales_exec_menu_matches_the_prototype_plus_orders(): void
    {
        $this->assertSame([
            'Home', 'Leads', 'Universe', 'Accounts', 'Doctors', 'Opportunities', 'Quotations',
            'Orders', 'Approvals', 'Demos', 'Toumai programme', 'Tenders', 'Events', 'Visit plans', 'Forecast',
            'Targets', 'Serial traceability', 'Library', 'Reports',
        ], $this->labels(Role::Exec));
    }

    public function test_rm_and_nsm_add_dealer_orders_after_targets(): void
    {
        foreach ([Role::Rm, Role::Nsm] as $role) {
            $labels = $this->labels($role);
            $at = array_search('Targets', $labels, true);
            $this->assertSame('Dealer orders', $labels[$at + 1], $role->value);
            $this->assertCount(20, $labels, $role->value);
        }
    }

    public function test_dealer_menu_matches_the_prototype(): void
    {
        $this->assertSame([
            'Dealer home', 'Price list', 'Orders & end-user POs', 'Secondary sales',
            'Serial traceability', 'Leads to Healthware', 'Service requests', 'Library',
        ], $this->labels(Role::Dealer));
    }

    public function test_admin_has_no_sales_screens(): void
    {
        $labels = $this->labels(Role::Admin);
        $this->assertSame('Admin', $labels[0]);
        foreach (['Leads', 'Opportunities', 'Quotations', 'Approvals'] as $sales) {
            $this->assertNotContains($sales, $labels);
        }
    }

    public function test_clinical_apps_menu_matches_the_prototype(): void
    {
        $this->assertSame([
            'My clinical desk', 'Demos & units', 'Clinical visit plans', 'Toumai programme',
            'Accounts', 'Doctors', 'Library',
        ], $this->labels(Role::ClinicalApps));
    }

    public function test_every_role_has_a_menu_with_unique_keys(): void
    {
        foreach (Role::cases() as $role) {
            $keys = array_column(Navigation::for($role), 'key');
            $this->assertNotEmpty($keys, $role->value);
            $this->assertSame($keys, array_values(array_unique($keys)), $role->value);
        }
    }

    public function test_phone_tabs_follow_the_prototype(): void
    {
        $tabs = fn (Role $r) => array_column(Navigation::tabs($r), 'label');
        $this->assertSame(['Today', 'Accounts', 'Pipeline', 'Demos'], $tabs(Role::Exec));
        $this->assertSame(['Today', 'Accounts', 'Pipeline', 'Demos'], $tabs(Role::Nsm));
        $this->assertSame(['Desk', 'Demos', 'Accounts', 'Library'], $tabs(Role::ClinicalApps));
        $this->assertSame(['Home', 'Library'], $tabs(Role::Dealer));
        $this->assertSame([], $tabs(Role::Admin));
        foreach (Role::cases() as $role) {
            $this->assertLessThanOrEqual(4, count(Navigation::tabs($role)), 'four tabs and More at most');
        }
    }
}
