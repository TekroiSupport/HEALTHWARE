<?php

namespace Tests\Unit\Domain;

use App\Domain\Demos\DemoAvailability as A;
use PHPUnit\Framework\TestCase;

/**
 * Section 11.1 and the requirement's cases 0 to 4.
 */
class DemoAvailabilityTest extends TestCase
{
    private const TODAY = '2027-01-01';

    private const US = ['ultrasound' => true, 'serial' => 'US-1001'];

    private const OTHER = ['ultrasound' => false, 'serial' => 'RW-2001'];

    /** Case 1: US-1001 booked 1 to 5 Jan (here 10 to 14 Jan, so it is in the future). */
    private const BOOKED = ['id' => 7, 'no' => 'DM-1007', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-14', 'returned_on' => null, 'holder' => 'Anand Rao', 'location' => 'Sunrise Hospital'];

    public function test_case_0_ultrasound_needs_three_days_lead_time_others_none(): void
    {
        $r = A::check(self::US, ['starts_on' => '2027-01-03', 'ends_on' => '2027-01-04'], [], self::TODAY);
        $this->assertFalse($r['ok']);
        $this->assertSame(['An ultrasound demo can start 3 days from today at the earliest (4 Jan 2027).'], $r['problems']);
        $this->assertTrue(A::check(self::US, ['starts_on' => '2027-01-04', 'ends_on' => '2027-01-04'], [], self::TODAY)['ok']);

        $this->assertTrue(A::check(self::OTHER, ['starts_on' => self::TODAY, 'ends_on' => self::TODAY], [], self::TODAY)['ok']);
        $this->assertSame(['The start date cannot be in the past.'], A::check(self::OTHER, ['starts_on' => '2026-12-31', 'ends_on' => '2027-01-02'], [], self::TODAY)['problems']);
    }

    public function test_dates_in_the_wrong_order(): void
    {
        $this->assertSame(['The end date must be on or after the start date.'], A::check(self::OTHER, ['starts_on' => '2027-01-05', 'ends_on' => '2027-01-04'], [], self::TODAY)['problems']);
    }

    public function test_case_1_and_2_the_unit_is_blocked_until_end_plus_seven_days(): void
    {
        // inside the booking
        $r = A::check(self::US, ['starts_on' => '2027-01-12', 'ends_on' => '2027-01-13'], [self::BOOKED], self::TODAY);
        $this->assertFalse($r['ok']);
        $this->assertSame(['no' => 'DM-1007', 'holder' => 'Anand Rao', 'location' => 'Sunrise Hospital', 'until' => '2027-01-21'], $r['clash']);
        $this->assertSame('2027-01-22', $r['nextFree']);
        $this->assertSame(['US-1001 is held by Anand Rao (DM-1007) at Sunrise Hospital until 21 Jan 2027. Next free for these many days: 22 Jan 2027.'], $r['problems']);

        // the last day of the 7-day block, and the day after it
        $this->assertFalse(A::check(self::US, ['starts_on' => '2027-01-21', 'ends_on' => '2027-01-22'], [self::BOOKED], self::TODAY)['ok']);
        $this->assertTrue(A::check(self::US, ['starts_on' => '2027-01-22', 'ends_on' => '2027-01-23'], [self::BOOKED], self::TODAY)['ok']);
    }

    public function test_a_new_booking_needs_its_own_seven_days_before_the_next_one(): void
    {
        // ends 2 Jan: blocked to 9 Jan, the day before the next booking starts
        $this->assertTrue(A::check(self::OTHER, ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-02'], [self::BOOKED], self::TODAY)['ok']);
        // ends 3 Jan: blocked to 10 Jan, the start of the next booking
        $r = A::check(self::OTHER, ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-03'], [self::BOOKED], self::TODAY);
        $this->assertFalse($r['ok']);
        $this->assertSame('2027-01-22', $r['nextFree']);
    }

    public function test_case_3_an_extension_moves_the_block(): void
    {
        $extended = ['starts_on' => '2027-01-10', 'ends_on' => '2027-01-17', 'id' => 7, 'extension' => true];
        // the booking itself does not clash with its own extension
        $this->assertTrue(A::check(self::US, $extended, [self::BOOKED], self::TODAY)['ok']);

        // another booking from 25 Jan: the extension would block the unit to 24 Jan, fine; to 18 Jan + 7 = 25 Jan, not
        $later = ['id' => 8, 'no' => 'DM-1008', 'starts_on' => '2027-01-25', 'ends_on' => '2027-01-26', 'returned_on' => null];
        $this->assertTrue(A::check(self::US, $extended, [self::BOOKED, $later], self::TODAY)['ok']);
        $this->assertFalse(A::check(self::US, ['ends_on' => '2027-01-18'] + $extended, [self::BOOKED, $later], self::TODAY)['ok']);

        // an extension of a demo already running is not refused for its past start date
        $this->assertTrue(A::check(self::US, ['starts_on' => '2026-12-28', 'ends_on' => '2027-01-03', 'id' => 9, 'extension' => true], [], self::TODAY)['ok']);
    }

    public function test_case_4_a_returned_unit_is_free_from_the_day_it_is_back(): void
    {
        $returned = ['returned_on' => '2027-01-12'] + self::BOOKED;
        $this->assertSame('2027-01-11', A::blockedUntil($returned));
        $this->assertTrue(A::check(self::OTHER, ['starts_on' => '2027-01-12', 'ends_on' => '2027-01-13'], [$returned], self::TODAY)['ok']);
        $this->assertFalse(A::check(self::OTHER, ['starts_on' => '2027-01-11', 'ends_on' => '2027-01-13'], [$returned], self::TODAY)['ok']);

        // back on its first day: it never held the unit
        $this->assertTrue(A::check(self::OTHER, ['starts_on' => '2027-01-10', 'ends_on' => '2027-01-10'], [['returned_on' => '2027-01-10'] + self::BOOKED], self::TODAY)['ok']);
    }

    public function test_d7_a_unit_not_returned_after_end_plus_seven_takes_future_bookings_but_is_overdue(): void
    {
        $late = ['id' => 3, 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-20', 'returned_on' => null];
        $this->assertTrue(A::overdue($late, self::TODAY));      // 20 Dec + 7 = 27 Dec < 1 Jan
        $this->assertFalse(A::overdue($late, '2026-12-27'));
        $this->assertFalse(A::overdue(['returned_on' => '2026-12-30'] + $late, self::TODAY));
        $this->assertTrue(A::check(self::OTHER, ['starts_on' => '2027-01-05', 'ends_on' => '2027-01-06'], [$late], self::TODAY)['ok']);
    }

    public function test_next_free_skips_back_to_back_bookings(): void
    {
        $a = ['id' => 1, 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-03', 'returned_on' => null];  // blocks to 10 Jan
        $b = ['id' => 2, 'starts_on' => '2027-01-12', 'ends_on' => '2027-01-14', 'returned_on' => null];  // blocks to 21 Jan
        // 3 days from 11 Jan would block to 20 Jan, into b: next free is 22 Jan
        $this->assertSame('2027-01-22', A::nextFree(false, 3, [$b, $a], self::TODAY));
        $this->assertSame('2027-01-04', A::nextFree(true, 1, [], self::TODAY));
        $this->assertSame(5, A::days('2027-01-01', '2027-01-05'));
    }
}
