<?php

namespace Tests\Unit\Domain;

use App\Domain\Toumai\ToumaiRules as T;
use PHPUnit\Framework\TestCase;

class ToumaiRulesTest extends TestCase
{
    private function facts(array $o = []): array
    {
        return [...['survey' => ['Power and UPS' => 'OK', 'Network' => 'OK'], 'surveyItems' => ['Power and UPS', 'Network'], 'firstCaseOn' => '2027-01-10',
            'surgeonsTrained' => 2, 'theatreTrained' => 6, 'casesDone' => 1], ...$o];
    }

    public function test_steps_in_order(): void
    {
        $this->assertSame('R2', T::next('R1'));
        $this->assertSame('R5', T::next('R4'));
        $this->assertSame(T::LIVE, T::next('R5'));
        $this->assertSame('R3 Surgeon training', T::label('R3'));
        $this->assertSame('Live', T::label(T::LIVE));
    }

    public function test_what_each_step_needs(): void
    {
        foreach (['R1', 'R2', 'R3', 'R4', 'R5'] as $step) {
            $this->assertSame([], T::missing($step, $this->facts()), $step);
        }
        $this->assertSame(['Survey: Network OK'], T::missing('R1', $this->facts(['survey' => ['Power and UPS' => 'OK', 'Network' => 'ACTION']])));
        $this->assertSame(['Survey: Power and UPS OK', 'Survey: Network OK'], T::missing('R1', $this->facts(['survey' => []])));
        $this->assertSame(['First case date scheduled'], T::missing('R2', $this->facts(['firstCaseOn' => null])));
        $this->assertSame(['Number of surgeons trained'], T::missing('R3', $this->facts(['surgeonsTrained' => 0])));
        $this->assertSame(['Number of theatre staff trained'], T::missing('R4', $this->facts(['theatreTrained' => 0])));
        $this->assertSame(['First case done and logged'], T::missing('R5', $this->facts(['casesDone' => 0])));
        $this->assertSame(['The site is live already.'], T::missing(T::LIVE, $this->facts()));
    }

    public function test_instrument_life(): void
    {
        $this->assertSame(['left' => 25, 'status' => 'In use', 'warn' => false, 'usable' => true], T::instrument(30, 5));
        $this->assertSame(['left' => 10, 'status' => '10 uses left', 'warn' => true, 'usable' => true], T::instrument(30, 20));
        $this->assertSame(['left' => 0, 'status' => 'End of life', 'warn' => true, 'usable' => false], T::instrument(30, 31));
    }

    public function test_when_a_case_can_be_logged(): void
    {
        $ok = [['name' => 'Needle holder', 'usable' => true]];
        $this->assertNull(T::caseProblem('R3', '2027-01-10', '2027-01-10', $ok));
        $this->assertNull(T::caseProblem(T::LIVE, '2027-01-09', '2027-01-10', $ok));
        $this->assertSame('Cases are logged once the first case is scheduled and the survey is done (from R3).', T::caseProblem('R2', '2027-01-10', '2027-01-10', $ok));
        $this->assertSame('A case is logged once it is done: the date cannot be in the future.', T::caseProblem('R5', '2027-01-11', '2027-01-10', $ok));
        $this->assertSame('Scissors has reached the end of its life.', T::caseProblem('R5', '2027-01-10', '2027-01-10', [['name' => 'Scissors', 'usable' => false]]));
    }
}
