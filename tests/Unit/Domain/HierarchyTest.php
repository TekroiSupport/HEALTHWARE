<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\DataScope;
use App\Domain\Identity\Hierarchy;
use App\Domain\Identity\Role;
use App\Domain\Identity\Scope;
use PHPUnit\Framework\TestCase;

class HierarchyTest extends TestCase
{
    /**
     * NSM 1; RMs 10 (South) and 20 (West); Execs 11, 12 under 10 and 21 under 20;
     * Clinical Apps 13 under 10; Admin 99 with no manager.
     */
    private function org(): Hierarchy
    {
        return new Hierarchy([
            1 => ['role' => Role::Nsm, 'manager' => null],
            10 => ['role' => Role::Rm, 'manager' => 1],
            20 => ['role' => Role::Rm, 'manager' => 1],
            11 => ['role' => Role::Exec, 'manager' => 10],
            12 => ['role' => Role::Exec, 'manager' => 10],
            13 => ['role' => Role::ClinicalApps, 'manager' => 10],
            21 => ['role' => Role::Exec, 'manager' => 20],
            99 => ['role' => Role::Admin, 'manager' => null],
        ]);
    }

    public function test_reports_include_indirect_reports(): void
    {
        $this->assertSame([10, 11, 12, 13, 20, 21], $this->org()->reportsOf(1));
        $this->assertSame([11, 12, 13], $this->org()->reportsOf(10));
        $this->assertSame([], $this->org()->reportsOf(11));
    }

    public function test_a_loop_in_the_data_does_not_hang(): void
    {
        $loop = new Hierarchy([
            1 => ['role' => Role::Rm, 'manager' => 2],
            2 => ['role' => Role::Rm, 'manager' => 1],
        ]);
        $this->assertSame([2], $loop->reportsOf(1));
    }

    public function test_exec_must_report_to_an_rm(): void
    {
        $org = $this->org();
        $this->assertNull(Hierarchy::managerProblem(11, Role::Exec, 20, Role::Rm, $org));
        $this->assertSame('Sales Exec must report to a Regional Manager.', Hierarchy::managerProblem(11, Role::Exec, 1, Role::Nsm, $org));
        $this->assertSame('Sales Exec must report to a Regional Manager.', Hierarchy::managerProblem(11, Role::Exec, null, null, $org));
    }

    public function test_clinical_apps_must_report_to_an_rm(): void
    {
        $this->assertSame('Clinical Apps must report to a Regional Manager.', Hierarchy::managerProblem(13, Role::ClinicalApps, null, null, $this->org()));
    }

    public function test_a_dealer_reports_to_the_rm_who_looks_after_it(): void
    {
        $this->assertNull(Hierarchy::managerProblem(0, Role::Dealer, 20, Role::Rm, $this->org()));
        $this->assertSame('Dealer must report to a Regional Manager.', Hierarchy::managerProblem(0, Role::Dealer, null, null, $this->org()));
        $this->assertSame('Dealer must report to a Regional Manager.', Hierarchy::managerProblem(0, Role::Dealer, 11, Role::Exec, $this->org()));
    }

    public function test_rm_must_report_to_the_nsm(): void
    {
        $org = $this->org();
        $this->assertNull(Hierarchy::managerProblem(10, Role::Rm, 1, Role::Nsm, $org));
        $this->assertSame('Regional Manager must report to a National Sales Manager.', Hierarchy::managerProblem(10, Role::Rm, 20, Role::Rm, $org));
    }

    public function test_nsm_reports_to_nobody(): void
    {
        $org = $this->org();
        $this->assertNull(Hierarchy::managerProblem(1, Role::Nsm, null, null, $org));
        $this->assertNotNull(Hierarchy::managerProblem(1, Role::Nsm, 99, Role::Admin, $org));
    }

    public function test_other_roles_may_have_any_manager_or_none(): void
    {
        $org = $this->org();
        $this->assertNull(Hierarchy::managerProblem(99, Role::Admin, null, null, $org));
        $this->assertNull(Hierarchy::managerProblem(50, Role::Finance, 1, Role::Nsm, $org));
    }

    public function test_no_one_reports_to_themselves_or_to_their_own_report(): void
    {
        $org = $this->org();
        $this->assertSame('A user cannot report to themselves.', Hierarchy::managerProblem(50, Role::Finance, 50, Role::Finance, $org));
        $this->assertSame('That manager already reports to this user.', Hierarchy::managerProblem(1, Role::Finance, 10, Role::Rm, $org));
    }

    public function test_scope_of_each_level(): void
    {
        $org = $this->org();

        $exec = DataScope::for(11, Role::Exec, $org);
        $this->assertSame(Scope::Own, $exec->level);
        $this->assertSame([11], $exec->ownerIds);

        $rm = DataScope::for(10, Role::Rm, $org);
        $this->assertSame(Scope::Team, $rm->level);
        $this->assertSame([10, 11, 12, 13], $rm->ownerIds);

        $nsm = DataScope::for(1, Role::Nsm, $org);
        $this->assertTrue($nsm->isEverything());

        $dealer = DataScope::for(500, Role::Dealer, $org);
        $this->assertSame([], $dealer->ownerIds);
    }

    public function test_rm_cannot_see_another_regions_exec(): void
    {
        $rm = DataScope::for(10, Role::Rm, $this->org());
        $this->assertTrue($rm->allowsOwner(11));
        $this->assertFalse($rm->allowsOwner(21));
        $this->assertFalse($rm->allowsOwner(null));
    }

    public function test_national_scope_allows_any_owner(): void
    {
        $nsm = DataScope::for(1, Role::Nsm, $this->org());
        $this->assertTrue($nsm->allowsOwner(21));
        $this->assertTrue($nsm->allowsOwner(null));
    }

    public function test_a_filter_narrows_but_never_widens(): void
    {
        $org = $this->org();

        $rm = DataScope::for(10, Role::Rm, $org)->narrowTo([11, 21]);
        $this->assertSame([11], $rm->ownerIds);

        $exec = DataScope::for(11, Role::Exec, $org)->narrowTo([12]);
        $this->assertSame([], $exec->ownerIds);

        $nsm = DataScope::for(1, Role::Nsm, $org)->narrowTo([21, 21]);
        $this->assertSame([21], $nsm->ownerIds);
    }
}
