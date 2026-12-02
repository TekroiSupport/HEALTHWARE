<?php

namespace Tests\Unit\Domain;

use App\Domain\Demos\DemoAvailability;
use App\Domain\Demos\DemoFeedback;
use App\Domain\Demos\Pcpndt;
use PHPUnit\Framework\TestCase;

class PcpndtAndFeedbackTest extends TestCase
{
    private const DOCS = ['REG' => 'Registration certificate', 'FORM_F' => 'Form F undertaking'];

    public function test_a_clearance_covers_a_demo_ending_on_or_before_its_date(): void
    {
        $this->assertTrue(Pcpndt::covers('2027-01-14', '2027-01-14'));
        $this->assertFalse(Pcpndt::covers('2027-01-13', '2027-01-14'));
        $this->assertFalse(Pcpndt::covers(null, '2027-01-14'));
    }

    public function test_clearing_needs_every_document_and_a_valid_date(): void
    {
        $this->assertSame([], Pcpndt::clearProblems(self::DOCS, ['REG', 'FORM_F'], '2027-12-31', '2027-01-14', '2027-01-04'));
        $this->assertSame(['Upload: Form F undertaking.', 'Give the date the registration is valid until.'],
            Pcpndt::clearProblems(self::DOCS, ['REG'], null, '2027-01-14', '2027-01-04'));
        $this->assertSame(['The registration has expired.'], Pcpndt::clearProblems(self::DOCS, ['REG', 'FORM_F'], '2027-01-03', '2027-01-14', '2027-01-04'));
        $this->assertSame(['The registration must be valid until the demo ends (14 Jan 2027).'],
            Pcpndt::clearProblems(self::DOCS, ['REG', 'FORM_F'], '2027-01-10', '2027-01-14', '2027-01-04'));
    }

    public function test_the_feedback_form_needs_a_report_who_gave_it_and_every_score_from_1_to_5(): void
    {
        $q = ['IMAGE', 'EASE', 'BUY'];
        $this->assertSame([
            'report' => "Write the engineer's report.",
            'given_by' => 'Say who gave the feedback.',
            'scores' => 'Rate every question from 1 to 5 (3 missing).',
        ], DemoFeedback::problems($q, []));
        $this->assertSame(['scores' => 'Rate every question from 1 to 5 (3 missing).'],
            DemoFeedback::problems($q, ['report' => 'x', 'given_by' => 'Dr. X', 'scores' => ['IMAGE' => 0, 'EASE' => 6, 'BUY' => 4.5]]));
        $this->assertSame([], DemoFeedback::problems($q, ['report' => 'x', 'given_by' => 'Dr. X', 'scores' => ['IMAGE' => '5', 'EASE' => 1, 'BUY' => 3]]));

        $this->assertSame(4.2, DemoFeedback::average(['a' => 5, 'b' => 4, 'c' => 4, 'd' => 3, 'e' => 5, 'f' => 4]));
        $this->assertNull(DemoFeedback::average([]));
    }

    public function test_dispatch_is_blocked_while_the_unit_is_out_on_another_demo_or_needs_service(): void
    {
        $out = ['id' => 1, 'no' => 'DM-1001', 'status' => 'AT_SITE', 'ends_on' => '2027-01-06', 'returned_on' => null, 'location' => 'Sunrise'];
        $this->assertSame(['RW-2001 is still out on DM-1001 at Sunrise (due back 6 Jan 2027). It can leave once it is back in the warehouse.'],
            DemoAvailability::dispatchProblems('RW-2001', 'GOOD', [$out]));
        $this->assertSame([], DemoAvailability::dispatchProblems('RW-2001', 'GOOD', [['status' => 'RETURNED', 'returned_on' => '2027-01-07'] + $out]));
        $this->assertSame([], DemoAvailability::dispatchProblems('RW-2001', 'GOOD', [['status' => 'APPROVED'] + $out]));
        $this->assertSame(['RW-2001 needs service before it can go out.'], DemoAvailability::dispatchProblems('RW-2001', 'NEEDS_SERVICE', []));
    }
}
