<?php

namespace Tests\Unit\Domain;

use App\Domain\Accounts\Ageing as A;
use PHPUnit\Framework\TestCase;

class AgeingTest extends TestCase
{
    public function test_days_overdue_and_buckets(): void
    {
        $this->assertSame(0, A::daysOverdue('2026-12-10', '2026-12-02'), 'not due yet');
        $this->assertSame(0, A::daysOverdue('2026-12-02', '2026-12-02'));
        $this->assertSame(31, A::daysOverdue('2026-11-01', '2026-12-02'));

        $this->assertSame('Not due', A::bucket(0));
        $this->assertSame('1–30 days', A::bucket(1));
        $this->assertSame('1–30 days', A::bucket(30));
        $this->assertSame('31–60 days', A::bucket(31));
        $this->assertSame('61–90 days', A::bucket(90));
        $this->assertSame('Over 90 days', A::bucket(91));
    }

    public function test_summary_with_unused_credit(): void
    {
        $s = A::summary([
            ['due' => '2026-12-20', 'balance' => 100000.0],
            ['due' => '2026-11-20', 'balance' => 50000.5],
            ['due' => '2026-08-01', 'balance' => 25000.0],
        ], '2026-12-02', 5000.0);

        $this->assertSame(['Not due' => 100000.0, '1–30 days' => 50000.5, '31–60 days' => 0.0, '61–90 days' => 0.0, 'Over 90 days' => 25000.0], $s['buckets']);
        $this->assertSame(170000.5, $s['total'], 'balances less the credit not yet used');
        $this->assertSame(75000.5, $s['overdue']);
        $this->assertSame(123, $s['oldestDays']);

        $this->assertSame(['total' => 0.0, 'overdue' => 0.0, 'oldestDays' => 0], array_intersect_key(A::summary([], '2026-12-02'), array_flip(['total', 'overdue', 'oldestDays'])));
    }
}
