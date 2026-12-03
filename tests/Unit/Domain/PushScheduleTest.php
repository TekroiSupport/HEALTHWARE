<?php

namespace Tests\Unit\Domain;

use App\Domain\Reports\PushSchedule as P;
use PHPUnit\Framework\TestCase;

class PushScheduleTest extends TestCase
{
    public function test_when_a_push_is_due(): void
    {
        $this->assertTrue(P::due('daily', '2026-12-15', '2026-12-14'));
        $this->assertFalse(P::due('daily', '2026-12-15', '2026-12-15'), 'once a day');
        $this->assertTrue(P::due('weekly', '2026-12-14', null), 'a Monday');
        $this->assertFalse(P::due('weekly', '2026-12-15', null));
        $this->assertTrue(P::due('monthly', '2027-01-01', '2026-12-01'));
        $this->assertFalse(P::due('monthly', '2027-01-02', null));
        $this->assertFalse(P::due('hourly', '2027-01-01', null));
    }

    public function test_which_month_it_covers(): void
    {
        $this->assertSame('2026-12', P::period('daily', '2026-12-15'));
        $this->assertSame('2026-11', P::period('daily', '2026-12-01'), 'on the 1st, the month that ended');
        $this->assertSame('2026-12', P::period('weekly', '2026-12-14'));
        $this->assertSame('2026-12', P::period('monthly', '2027-01-01'));
        $this->assertSame('2026-02', P::period('monthly', '2026-03-01'));
    }
}
