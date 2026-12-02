<?php

namespace Tests\Unit\Domain;

use App\Domain\Activities\ActivityRules as R;
use PHPUnit\Framework\TestCase;

class ActivityRulesTest extends TestCase
{
    private const TODAY = '2026-11-05';

    public function test_planning_needs_type_time_and_a_link(): void
    {
        $this->assertSame([
            'type' => 'Choose the type of activity.',
            'starts_at' => 'Choose the date and time.',
            'links' => 'Link the activity to a lead, opportunity, account or doctor.',
        ], R::planProblems([]));
        $this->assertSame([], R::planProblems(['type' => 'CALL', 'starts_at' => '2026-11-05 11:30', 'links' => 2]));
    }

    public function test_completing_needs_an_outcome_and_a_next_action(): void
    {
        $this->assertSame([
            'outcome' => 'Choose the outcome.',
            'next_action' => 'Choose the next action, or None.',
        ], R::completeProblems(R::PLANNED, 'CALL', ['today' => self::TODAY]));

        $this->assertSame([], R::completeProblems(R::PLANNED, 'CALL', ['outcome' => 'INTERESTED', 'next_action' => 'NONE', 'today' => self::TODAY]));
    }

    public function test_a_next_action_needs_a_future_follow_up_date(): void
    {
        $base = ['outcome' => 'INTERESTED', 'next_action' => 'DEMO', 'today' => self::TODAY];

        $this->assertSame(['follow_up_on' => 'Set the follow-up date.'], R::completeProblems(R::PLANNED, 'CALL', $base));
        $this->assertSame(['follow_up_on' => 'The follow-up date must be after today.'], R::completeProblems(R::PLANNED, 'CALL', $base + ['follow_up_on' => self::TODAY]));
        $this->assertSame([], R::completeProblems(R::PLANNED, 'CALL', $base + ['follow_up_on' => '2026-11-12']));
    }

    public function test_other_outcome_needs_remarks(): void
    {
        $this->assertSame(['remarks' => 'Say what the outcome was.'], R::completeProblems(R::PLANNED, 'CALL', ['outcome' => 'OTHER', 'next_action' => 'NONE', 'today' => self::TODAY]));
    }

    public function test_only_planned_activities_complete(): void
    {
        foreach ([R::COMPLETED, R::RESCHEDULED, R::CANCELLED] as $s) {
            $this->assertSame(['status' => 'Only a planned activity can be completed.'], R::completeProblems($s, 'CALL', ['today' => self::TODAY]), $s);
        }
    }

    public function test_overdue(): void
    {
        $this->assertTrue(R::isOverdue(R::PLANNED, '2026-11-05 09:30', '2026-11-05 10:00'));
        $this->assertFalse(R::isOverdue(R::PLANNED, '2026-11-05 11:30', '2026-11-05 10:00'));
        $this->assertFalse(R::isOverdue(R::COMPLETED, '2026-11-05 09:30', '2026-11-05 10:00'));
        $this->assertSame('Overdue', R::label(R::PLANNED, true));
        $this->assertSame('Planned', R::label(R::PLANNED, false));
    }

    public function test_reminder_window(): void
    {
        $now = '2026-11-05 10:00';
        $end = '2026-11-05 10:30';
        $this->assertTrue(R::reminderDue(R::PLANNED, '2026-11-05 10:20', null, $now, $end));
        $this->assertFalse(R::reminderDue(R::PLANNED, '2026-11-05 10:20', '2026-11-05 09:55', $now, $end), 'reminded once only');
        $this->assertFalse(R::reminderDue(R::PLANNED, '2026-11-05 11:00', null, $now, $end), 'too early');
        $this->assertFalse(R::reminderDue(R::PLANNED, '2026-11-05 09:50', null, $now, $end), 'already started: shows as overdue instead');
        $this->assertFalse(R::reminderDue(R::CANCELLED, '2026-11-05 10:20', null, $now, $end));
    }

    public function test_lead_contact_maps_to_an_activity_type(): void
    {
        $this->assertSame('CALL', R::typeForCommunication('CALL'));
        $this->assertSame('CALL', R::typeForCommunication('VIDEO'));
        $this->assertSame('SITE_VISIT', R::typeForCommunication('VISIT'));
        $this->assertSame('FOLLOW_UP', R::typeForCommunication('WHATSAPP'));
    }

    public function test_escalation_after_the_limit_once(): void
    {
        $now = '2026-11-06 10:00:00';
        $this->assertTrue(R::escalationDue('2026-11-05 10:00:00', null, $now, 24));
        $this->assertFalse(R::escalationDue('2026-11-05 10:00:01', null, $now, 24));
        $this->assertFalse(R::escalationDue('2026-11-01 10:00:00', '2026-11-02 10:00:00', $now, 24), 'escalated already');
    }
}
