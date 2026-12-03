<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Targets\Period as P;
use App\Domain\Targets\TargetRules as R;
use PHPUnit\Framework\TestCase;

class TargetRulesTest extends TestCase
{
    public function test_periods_follow_the_april_to_march_year(): void
    {
        $this->assertSame(['2026-12'], P::months('2026-12'));
        $this->assertSame(['2026-04', '2026-05', '2026-06'], P::months('2026-Q1'));
        $this->assertSame(['2026-10', '2026-11', '2026-12'], P::months('2026-Q3'));
        $this->assertSame(['2027-01', '2027-02', '2027-03'], P::months('2026-Q4'), 'Q4 is January to March of the next calendar year');
        $fy = P::months('FY2026');
        $this->assertSame(['2026-04', '2027-03', 12], [$fy[0], $fy[11], count($fy)]);
        $this->assertNull(P::months('2026-13'));
        $this->assertNull(P::months('2026-Q5'));
        $this->assertNull(P::months('next year'));
    }

    public function test_which_year_and_quarter_a_month_is_in(): void
    {
        $this->assertSame(2026, P::fiscalYear('2026-04'));
        $this->assertSame(2026, P::fiscalYear('2027-03'));
        $this->assertSame(2025, P::fiscalYear('2026-03'));
        $this->assertSame('2026-Q1', P::quarterOf('2026-04'));
        $this->assertSame('2026-Q2', P::quarterOf('2026-09'));
        $this->assertSame('2026-Q3', P::quarterOf('2026-12'));
        $this->assertSame('2026-Q4', P::quarterOf('2027-01'));
        $this->assertSame('2025-Q4', P::quarterOf('2026-03'));
    }

    public function test_labels_and_dates(): void
    {
        $this->assertSame('FY 2026–27', P::label('FY2026'));
        $this->assertSame('Q4 Jan 2027 – Mar 2027', P::label('2026-Q4'));
        $this->assertSame('Dec 2026', P::label('2026-12'));
        $this->assertSame(['2026-04-01', '2027-03-31'], P::dates('FY2026'));
        $this->assertSame(['2027-02-01', '2027-02-28'], P::dates('2027-02'));
    }

    public function test_who_sets_targets(): void
    {
        $this->assertNull(R::maySet(Role::Rm, true, false));
        $this->assertNull(R::maySet(Role::Nsm, true, false));
        $this->assertSame('Only the Regional Manager or the NSM sets targets.', R::maySet(Role::Exec, true, false));
        $this->assertSame('Only the Regional Manager or the NSM sets targets.', R::maySet(Role::Finance, true, false));
        $this->assertSame('This Sales Exec is not in your team.', R::maySet(Role::Rm, false, false));
        $this->assertSame('Finance has locked this month: its targets cannot change.', R::maySet(Role::Nsm, true, true));
        $this->assertTrue(R::mayLock(Role::Finance));
        $this->assertFalse(R::mayLock(Role::Nsm));
    }

    public function test_achievement_percent(): void
    {
        $this->assertSame(75.0, R::percent(750000.0, 1000000.0));
        $this->assertSame(112.3, R::percent(1123456.0, 1000000.0));
        $this->assertNull(R::percent(500.0, 0.0));
    }
}
