<?php

namespace Tests\Unit\Domain;

use App\Domain\Clinical\ClinicalRules as C;
use PHPUnit\Framework\TestCase;

class ClinicalRulesTest extends TestCase
{
    public function test_training_status_and_refreshers(): void
    {
        $this->assertSame('Scheduled', C::trainingStatus('SCHEDULED', '2027-01-10', 12, '2027-01-05'));
        $this->assertSame('Overdue', C::trainingStatus('SCHEDULED', '2027-01-04', 12, '2027-01-05'));
        $this->assertSame('Completed', C::trainingStatus('COMPLETED', '2026-02-01', 12, '2027-01-31'));
        $this->assertSame('Refresher due', C::trainingStatus('COMPLETED', '2026-02-01', 12, '2027-02-01'));
        $this->assertSame('Refresher due', C::trainingStatus('COMPLETED', '2026-08-01', 6, '2027-02-01'));
    }

    public function test_post_installation_visits_owed(): void
    {
        $days = [90, 30, 180]; // order does not matter
        $this->assertSame(['done' => 0, 'owed' => 3, 'next' => '2026-11-30', 'overdue' => false, 'daysLate' => 0], C::postInstall('2026-10-31', [], '2026-11-20', $days));
        $this->assertSame(['done' => 0, 'owed' => 3, 'next' => '2026-11-30', 'overdue' => true, 'daysLate' => 5], C::postInstall('2026-10-31', [], '2026-12-05', $days));
        // the first visit meets the 30-day check; the next is at 90 days
        $this->assertSame(['done' => 1, 'owed' => 3, 'next' => '2027-01-29', 'overdue' => false, 'daysLate' => 0], C::postInstall('2026-10-31', ['2026-11-28'], '2026-12-05', $days));
        // a visit before installation does not count
        $this->assertSame(0, C::postInstall('2026-10-31', ['2026-10-01'], '2026-11-01', $days)['done']);
        // all done
        $this->assertSame(['done' => 3, 'owed' => 3, 'next' => null, 'overdue' => false, 'daysLate' => 0], C::postInstall('2026-01-01', ['2026-01-30', '2026-04-01', '2026-07-01', '2026-08-01'], '2027-01-01', $days));
    }

    public function test_utilisation(): void
    {
        $this->assertSame(['percent' => 50.0, 'low' => true], C::utilisation(10, 20));
        $this->assertSame(['percent' => 60.0, 'low' => false], C::utilisation(12, 20));
        $this->assertSame(['percent' => 125.0, 'low' => false], C::utilisation(25, 20));
        $this->assertSame(['percent' => null, 'low' => false], C::utilisation(null, 20), 'not logged');
        $this->assertSame(['percent' => null, 'low' => false], C::utilisation(10, null), 'no expectation');
        $this->assertSame(['percent' => null, 'low' => false], C::utilisation(10, 0));
        $this->assertSame(['BASIC', 'TRAINED', 'EXPERT', 'CERTIFIED'], array_keys(C::LEVELS));
    }
}
