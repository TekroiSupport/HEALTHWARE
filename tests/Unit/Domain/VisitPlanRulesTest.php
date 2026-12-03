<?php

namespace Tests\Unit\Domain;

use App\Domain\Visits\VisitPlanRules as P;
use PHPUnit\Framework\TestCase;

class VisitPlanRulesTest extends TestCase
{
    public function test_week_starts_on_monday(): void
    {
        $this->assertSame('2026-11-30', P::weekStart('2026-11-30')); // Monday
        $this->assertSame('2026-11-30', P::weekStart('2026-12-03')); // Thursday
        $this->assertSame('2026-11-30', P::weekStart('2026-12-06')); // Sunday
        $this->assertSame('2026-12-28', P::weekStart('2027-01-01')); // across the year
    }

    public function test_adding_a_visit(): void
    {
        $add = fn (string $status, string $date, bool $account = true) => P::addProblems($status, '2026-11-30', $date, '2026-12-01', $account);

        $this->assertSame([], $add(P::DRAFT, '2026-12-05'));            // Saturday
        $this->assertSame([], $add(P::RETURNED, '2026-12-01'));         // today
        $this->assertSame(['date'], array_keys($add(P::DRAFT, '2026-12-06')));   // Sunday is not in the plan
        $this->assertSame(['date'], array_keys($add(P::DRAFT, '2026-12-07')));   // next week
        $this->assertSame('That day has passed.', $add(P::DRAFT, '2026-11-30')['date']);
        $this->assertSame(['account_id'], array_keys($add(P::DRAFT, '2026-12-02', false)));
        $this->assertStringContainsString('waiting for approval', $add(P::SUBMITTED, '2026-12-02')['plan']);
        $this->assertStringContainsString('unplanned visit', $add(P::APPROVED, '2026-12-02')['plan']);
    }

    public function test_submitting(): void
    {
        $this->assertSame([], P::submitProblems(P::DRAFT, 3, '2026-11-30', '2026-11-27'));
        $this->assertSame([], P::submitProblems(P::RETURNED, 1, '2026-11-30', '2026-12-05'));
        $this->assertSame(['plan' => 'Add at least one visit before submitting.'], P::submitProblems(P::DRAFT, 0, '2026-11-30', '2026-11-27'));
        $this->assertSame(['plan' => 'This week is over.'], P::submitProblems(P::DRAFT, 2, '2026-11-30', '2026-12-06'));
        $this->assertSame(['plan' => 'The plan is already approved.'], P::submitProblems(P::APPROVED, 2, '2026-11-30', '2026-11-27'));
        $this->assertSame(['plan' => 'The plan is already waiting for approval.'], P::submitProblems(P::SUBMITTED, 2, '2026-11-30', '2026-11-27'));
    }

    public function test_deciding(): void
    {
        $this->assertSame([], P::decideProblems(P::SUBMITTED, true, true, null));
        $this->assertSame([], P::decideProblems(P::SUBMITTED, true, false, 'Add Secunderabad'));
        $this->assertSame(['reason' => 'Say what to change.'], P::decideProblems(P::SUBMITTED, true, false, '  '));
        $this->assertSame(['plan'], array_keys(P::decideProblems(P::SUBMITTED, false, true, null)));
        $this->assertSame(['plan'], array_keys(P::decideProblems(P::DRAFT, true, true, null)));
        $this->assertSame(['plan'], array_keys(P::decideProblems(P::APPROVED, true, false, 'x')));
    }

    public function test_who_approves(): void
    {
        $this->assertTrue(P::isApprover(2, false, 5, 2));    // the owner's manager
        $this->assertTrue(P::isApprover(1, true, 5, 2));     // the NSM
        $this->assertFalse(P::isApprover(3, false, 5, 2));   // another RM
        $this->assertFalse(P::isApprover(5, false, 5, 5));   // never the owner
        $this->assertFalse(P::isApprover(1, true, 1, null)); // not even the NSM's own
    }

    public function test_before_the_week_and_labels(): void
    {
        $this->assertTrue(P::beforeWeek('2026-11-29 23:59:00', '2026-11-30'));
        $this->assertFalse(P::beforeWeek('2026-11-30 00:00:00', '2026-11-30'));
        $this->assertFalse(P::beforeWeek(null, '2026-11-30'));
        $this->assertTrue(P::editable(P::DRAFT));
        $this->assertTrue(P::editable(P::RETURNED));
        $this->assertFalse(P::editable(P::SUBMITTED));
        $this->assertFalse(P::editable(P::APPROVED));
        $this->assertSame(['Draft', 'Waiting for approval', 'Approved', 'Returned', 'X'], array_map(P::label(...), [P::DRAFT, P::SUBMITTED, P::APPROVED, P::RETURNED, 'X']));
    }
}
