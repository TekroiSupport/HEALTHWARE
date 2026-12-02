<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Leads\LeadFlow;
use App\Domain\Leads\LeadStatus as S;
use PHPUnit\Framework\TestCase;

class LeadFlowTest extends TestCase
{
    private const TODAY = '2026-11-05';

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function check(S $from, S $to, array $input = [], Role $role = Role::Exec): array
    {
        return LeadFlow::check($from, $to, $role, $input + ['today' => self::TODAY]);
    }

    public function test_every_allowed_move_for_a_sales_exec(): void
    {
        $allowed = [
            'ASSIGNED' => ['CONTACTED', 'COLD_CALL', 'CLOSED'],
            'CONTACTED' => ['PROFILED', 'COLD_CALL', 'CLOSED'],
            'PROFILED' => ['QUALIFIED', 'COLD_CALL', 'CLOSED'],
            'QUALIFIED' => ['COLD_CALL', 'CLOSED'],
            'COLD_CALL' => ['CONTACTED', 'CLOSED'],
            'CLOSED' => [],
            'NEW' => [],
            'CONVERTED' => [],
        ];

        foreach (S::cases() as $from) {
            $this->assertSame(
                $allowed[$from->value],
                array_map(fn (S $s) => $s->value, LeadFlow::choices($from, Role::Exec)),
                $from->value,
            );
        }
    }

    public function test_only_an_rm_or_the_nsm_reopens_a_closed_lead(): void
    {
        $this->assertSame([S::Assigned], LeadFlow::choices(S::Closed, Role::Rm));
        $this->assertSame([S::Assigned], LeadFlow::choices(S::Closed, Role::Nsm));
        $this->assertSame([], LeadFlow::choices(S::Closed, Role::Exec));

        $this->assertSame(['remarks' => 'Say why the lead is reopened.'], $this->check(S::Closed, S::Assigned, [], Role::Rm));
        $this->assertSame([], $this->check(S::Closed, S::Assigned, ['remarks' => 'Budget approved after all'], Role::Rm));
    }

    public function test_admin_has_no_moves(): void
    {
        foreach (S::cases() as $from) {
            $this->assertSame([], LeadFlow::choices($from, Role::Admin));
        }
    }

    public function test_a_move_not_allowed_is_refused_with_a_reason(): void
    {
        $this->assertSame(['status' => 'A lead that is Assigned cannot become Qualified.'], $this->check(S::Assigned, S::Qualified));
        $this->assertSame(['status' => 'A lead that is Converted cannot become Closed.'], $this->check(S::Converted, S::Closed));
    }

    public function test_contacted_needs_how(): void
    {
        $this->assertSame(['communication_type' => 'Say how you contacted them.'], $this->check(S::Assigned, S::Contacted));
        $this->assertSame([], $this->check(S::Assigned, S::Contacted, ['communication_type' => 'CALL']));
    }

    public function test_profiled_needs_a_complete_profile(): void
    {
        $this->assertArrayHasKey('status', $this->check(S::Contacted, S::Profiled, ['profile_complete' => false]));
        $this->assertSame([], $this->check(S::Contacted, S::Profiled, ['profile_complete' => true]));
    }

    public function test_cold_call_needs_a_reason_and_a_future_follow_up(): void
    {
        $this->assertSame([
            'cold_call_reason' => 'Choose the reason it is a cold call.',
            'follow_up_on' => 'Set a follow-up date, or close the lead instead.',
        ], $this->check(S::Contacted, S::ColdCall));

        $this->assertSame(
            ['follow_up_on' => 'The follow-up date must be after today.'],
            $this->check(S::Contacted, S::ColdCall, ['cold_call_reason' => 'NO_BUDGET', 'follow_up_on' => self::TODAY]),
        );

        $this->assertSame(
            ['remarks' => 'Say what the reason is.'],
            $this->check(S::Contacted, S::ColdCall, ['cold_call_reason' => 'OTHER', 'follow_up_on' => '2027-02-01']),
        );

        $this->assertSame([], $this->check(S::Contacted, S::ColdCall, ['cold_call_reason' => 'NO_BUDGET', 'follow_up_on' => '2027-02-01']));
    }

    public function test_closing_needs_a_reason(): void
    {
        $this->assertSame(['closure_reason' => 'Choose why the lead is closed.'], $this->check(S::ColdCall, S::Closed));
        $this->assertSame(['remarks' => 'Say why the lead is closed.'], $this->check(S::ColdCall, S::Closed, ['closure_reason' => 'OTHER', 'remarks' => '  ']));
        $this->assertSame([], $this->check(S::ColdCall, S::Closed, ['closure_reason' => 'NOT_INTERESTED']));
    }

    public function test_who_assigns_and_where_leads_start(): void
    {
        $this->assertTrue(LeadFlow::mayAssign(Role::Rm));
        $this->assertTrue(LeadFlow::mayAssign(Role::Nsm));
        $this->assertFalse(LeadFlow::mayAssign(Role::Exec));
        $this->assertFalse(LeadFlow::mayAssign(Role::Admin));

        $this->assertSame(S::Assigned, LeadFlow::startStatus(Role::Exec));
        $this->assertSame(S::New, LeadFlow::startStatus(Role::Marketing));
        $this->assertSame(S::New, LeadFlow::startStatus(Role::Rm));
    }

    public function test_open_statuses(): void
    {
        $this->assertFalse(S::Converted->isOpen());
        $this->assertFalse(S::Closed->isOpen());
        $this->assertTrue(S::ColdCall->isOpen());
    }
}
