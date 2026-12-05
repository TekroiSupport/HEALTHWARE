<?php

namespace Tests\Unit\Domain;

use App\Domain\Visits\VisitRules as V;
use PHPUnit\Framework\TestCase;

class VisitRulesTest extends TestCase
{
    private function in(array $o = []): array
    {
        return [...['status' => 'PLANNED', 'checked_in' => false, 'date' => '2026-12-03', 'today' => '2026-12-03',
            'method' => V::GPS, 'lat' => 17.4239, 'lng' => 78.4483, 'accuracy' => 18, 'note' => null], ...$o];
    }

    public function test_check_in(): void
    {
        $this->assertSame([], V::checkInProblems($this->in()));
        $this->assertSame([], V::checkInProblems($this->in(['method' => V::NO_FIX, 'lat' => null, 'lng' => null, 'accuracy' => null, 'note' => 'Basement OT'])));
        $this->assertSame([], V::checkInProblems($this->in(['accuracy' => V::MAX_ACCURACY_M])));

        $this->assertSame(['visit' => 'Already checked in.'], V::checkInProblems($this->in(['checked_in' => true])));
        $this->assertSame(['visit'], array_keys(V::checkInProblems($this->in(['status' => 'COMPLETED']))));
        $this->assertSame(['visit'], array_keys(V::checkInProblems($this->in(['date' => '2026-12-04']))));
        $this->assertSame(['visit'], array_keys(V::checkInProblems($this->in(['date' => '2026-12-02']))));
        $this->assertSame(['method'], array_keys(V::checkInProblems($this->in(['method' => null]))));
        $this->assertSame(['note' => 'Say why there is no location.'], V::checkInProblems($this->in(['method' => V::NO_FIX, 'note' => ' '])));
    }

    public function test_the_fix(): void
    {
        $this->assertSame(['location'], array_keys(V::fixProblems(null, 78.4, 10)));
        $this->assertSame(['location'], array_keys(V::fixProblems('abc', 78.4, 10)));
        $this->assertSame(['location'], array_keys(V::fixProblems(91, 78.4, 10)));
        $this->assertSame(['location'], array_keys(V::fixProblems(17.4, -181, 10)));
        $this->assertStringContainsString('precise', V::fixProblems(17.4, 78.4, null)['location']);
        $this->assertStringContainsString('precise', V::fixProblems(17.4, 78.4, -1)['location']);
        $this->assertSame(['location' => 'The location is only good to 1,200 m. Step outside or wait for a better fix, or check in without it and say why.'], V::fixProblems(17.4, 78.4, 1200));
        $this->assertSame([], V::fixProblems('17.4', '78.4', '40'));
    }

    public function test_distance(): void
    {
        // Charminar to Secunderabad station: 0.0721° north (8.02 km) and 0.0269° east (2.86 km at this latitude), about 8.5 km
        $this->assertEqualsWithDelta(8.51, V::distanceKm(17.3616, 78.4747, 17.4337, 78.5016), 0.05);
        $this->assertSame(0.0, V::distanceKm(17.4, 78.4, 17.4, 78.4));
        // one degree of latitude: about 111.2 km
        $this->assertEqualsWithDelta(111.2, V::distanceKm(17.0, 78.0, 18.0, 78.0), 0.1);
    }

    public function test_a_days_travel(): void
    {
        $a = ['lat' => 17.3616, 'lng' => 78.4747];
        $b = ['lat' => 17.4337, 'lng' => 78.5016];
        $none = ['lat' => null, 'lng' => null];

        $this->assertSame(0.0, V::dayKm([]));
        $this->assertSame(0.0, V::dayKm([$a]));                  // the trip to the first visit is not known
        $this->assertSame(round(V::distanceKm(17.3616, 78.4747, 17.4337, 78.5016), 1), V::dayKm([$a, $b]));
        $this->assertSame(V::dayKm([$a, $b, $a]), round(2 * V::distanceKm(17.3616, 78.4747, 17.4337, 78.5016), 1));
        $this->assertSame(V::dayKm([$a, $b]), V::dayKm([$a, $none, $b])); // a check-in without location adds nothing
        $this->assertSame(0.0, V::dayKm([$none, $none]));
    }

    public function test_travel_amount(): void
    {
        $this->assertNull(V::travelAmount(42.5, null));
        $this->assertSame(212.5, V::travelAmount(42.5, 5.0));
        $this->assertSame(0.0, V::travelAmount(0.0, 5.0));
    }

    public function test_plan_vs_actual(): void
    {
        $v = fn (bool $planned, string $status, bool $in, string $date) => ['planned' => $planned, 'status' => $status, 'checked_in' => $in, 'date' => $date];
        $r = V::planVsActual([
            $v(true, 'COMPLETED', true, '2026-12-01'),   // visited
            $v(true, 'PLANNED', true, '2026-12-03'),     // checked in, outcome not yet logged: visited
            $v(true, 'COMPLETED', false, '2026-12-02'),  // logged without check-in: visited
            $v(true, 'PLANNED', false, '2026-12-02'),    // day passed: missed
            $v(true, 'CANCELLED', false, '2026-12-04'),  // cancelled: missed
            $v(true, 'PLANNED', false, '2026-12-03'),    // today, not yet: open
            $v(true, 'PLANNED', false, '2026-12-05'),    // later: open
            $v(false, 'COMPLETED', true, '2026-12-02'),  // unplanned
            $v(false, 'PLANNED', false, '2026-12-02'),   // an unplanned visit that never happened is not counted
        ], '2026-12-03');

        $this->assertSame(['planned' => 7, 'visited' => 3, 'missed' => 2, 'open' => 2, 'unplanned' => 1, 'compliance' => 60.0], $r);
        $this->assertNull(V::planVsActual([], '2026-12-03')['compliance']);
    }

    public function test_site_qr_check_in(): void
    {
        $base = ['status' => 'PLANNED', 'checked_in' => false, 'date' => '2026-12-15', 'today' => '2026-12-15'];
        // the code is the proof: no location needed
        $this->assertSame([], V::checkInProblems([...$base, 'method' => V::QR]));
        $this->assertSame(['visit' => 'Already checked in.'], V::checkInProblems([...$base, 'checked_in' => true, 'method' => V::QR]));
        $this->assertSame(['lat' => 17.41234, 'lng' => 78.45671, 'accuracy' => 18], V::keptLocation(V::QR, 17.41234, 78.45671, 18.2));
        $this->assertNull(V::keptLocation(V::QR, 17.4, 78.4, 900));   // a poor fix is left out, not refused
        $this->assertNull(V::keptLocation(V::QR, null, null, null));
        $this->assertNull(V::keptLocation(V::NO_FIX, 17.4, 78.4, 10));
        $this->assertSame(['lat' => 17.4, 'lng' => 78.4, 'accuracy' => 10], V::keptLocation(V::GPS, 17.4, 78.4, 10));
        $this->assertSame('site QR · location to 18 m', V::checkInLabel(V::QR, 18, null));
        $this->assertSame('site QR', V::checkInLabel(V::QR, null, null));
        $this->assertSame('location to 9 m', V::checkInLabel(V::GPS, 9, null));
        $this->assertSame('no location: basement', V::checkInLabel(V::NO_FIX, null, 'basement'));
    }
}
