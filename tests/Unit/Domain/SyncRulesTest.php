<?php

namespace Tests\Unit\Domain;

use App\Domain\Field\SyncRules as S;
use PHPUnit\Framework\TestCase;

class SyncRulesTest extends TestCase
{
    public function test_the_time_it_was_made_on_the_phone(): void
    {
        $now = '2026-12-03 12:00:00';
        $this->assertNull(S::recordedAtProblem('2026-12-03 09:15:00', $now));
        $this->assertNull(S::recordedAtProblem('2026-12-03 12:09:00', $now), 'a phone a few minutes fast is fine');
        $this->assertNull(S::recordedAtProblem('2026-11-26 12:00:00', $now), 'exactly seven days');
        $this->assertStringContainsString('clock is ahead', S::recordedAtProblem('2026-12-03 12:11:00', $now));
        $this->assertStringContainsString('more than 7 days', S::recordedAtProblem('2026-11-26 11:59:00', $now));
        $this->assertStringContainsString('missing', S::recordedAtProblem(null, $now));
        $this->assertStringContainsString('missing', S::recordedAtProblem('not a date', $now));
    }

    public function test_a_check_in_meets_the_visit_as_it_is_now(): void
    {
        $this->assertNull(S::checkInConflict('PLANNED', null));
        $this->assertSame(['message' => 'This visit was already checked in at 10:05. The first check-in is kept.', 'canKeepMine' => false], S::checkInConflict('PLANNED', '2026-12-03 10:05:00'));
        $this->assertSame('This visit was cancelled while you were offline, so it was not checked in.', S::checkInConflict('CANCELLED', null)['message']);
        $this->assertFalse(S::checkInConflict('RESCHEDULED', null)['canKeepMine']);
    }

    public function test_an_outcome_meets_the_activity_as_it_is_now(): void
    {
        $this->assertNull(S::completeConflict('PLANNED'));
        foreach (['COMPLETED' => 'marked done by someone else', 'RESCHEDULED' => 'rescheduled', 'CANCELLED' => 'cancelled'] as $status => $words) {
            $c = S::completeConflict($status);
            $this->assertStringContainsString("was {$words} while you were offline", $c['message']);
            $this->assertTrue($c['canKeepMine'], 'theirs can be kept as an activity of its own');
        }
    }

    public function test_a_decision_made_offline_applies_only_if_nothing_moved(): void
    {
        $this->assertNull(S::quoteDecisionConflict('PENDING', 'RM', 'RM', 'Pending RM'));
        $this->assertSame(['message' => 'This quotation changed while you were offline: it is now Pending NSM. Your decision was not applied.', 'canKeepMine' => false],
            S::quoteDecisionConflict('PENDING', 'NSM', 'RM', 'Pending NSM'));
        $this->assertNotNull(S::quoteDecisionConflict('APPROVED', null, 'NSM', 'Approved'));
        $this->assertNotNull(S::quoteDecisionConflict('DRAFT', null, 'RM', 'Draft'), 'sent back and being revised');
        $this->assertNotNull(S::quoteDecisionConflict('PENDING', null, null, 'Pending'));

        $this->assertNull(S::planDecisionConflict('SUBMITTED', 'Waiting for approval'));
        $this->assertSame('This week plan changed while you were offline: it is now returned. Your decision was not applied.', S::planDecisionConflict('RETURNED', 'Returned')['message']);
        $this->assertFalse(S::planDecisionConflict('APPROVED', 'Approved')['canKeepMine']);
    }
}
