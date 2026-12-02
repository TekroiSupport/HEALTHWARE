<?php

namespace Tests\Unit\Domain;

use App\Domain\Demos\DemoFlow as F;
use App\Domain\Identity\Role;
use PHPUnit\Framework\TestCase;

class DemoFlowTest extends TestCase
{
    private const ALL = [F::REQUESTED, F::PCPNDT_PENDING, F::APPROVED, F::DISPATCHED, F::AT_SITE, F::RETURNED, F::FEEDBACK_DONE, F::CLOSED, F::REJECTED, F::CANCELLED];

    /**
     * Every allowed move and every refused one (section 21, gate 6).
     */
    public function test_every_move_from_every_status(): void
    {
        $allowed = [
            'approve' => [F::REQUESTED => F::APPROVED],
            'reject' => [F::REQUESTED => F::REJECTED],
            'cancel' => [F::REQUESTED => F::CANCELLED, F::PCPNDT_PENDING => F::CANCELLED, F::APPROVED => F::CANCELLED],
            'clear_pcpndt' => [F::PCPNDT_PENDING => F::APPROVED],
            'dispatch' => [F::APPROVED => F::DISPATCHED],
            'arrive' => [F::DISPATCHED => F::AT_SITE],
            'return' => [F::DISPATCHED => F::RETURNED, F::AT_SITE => F::RETURNED],
            'feedback' => [F::RETURNED => F::FEEDBACK_DONE],
            'close' => [F::FEEDBACK_DONE => F::CLOSED],
            'extend' => [F::PCPNDT_PENDING => F::PCPNDT_PENDING, F::APPROVED => F::APPROVED, F::DISPATCHED => F::DISPATCHED, F::AT_SITE => F::AT_SITE],
            'decide_extension' => [F::PCPNDT_PENDING => F::PCPNDT_PENDING, F::APPROVED => F::APPROVED, F::DISPATCHED => F::DISPATCHED, F::AT_SITE => F::AT_SITE],
        ];

        foreach ($allowed as $action => $moves) {
            foreach (self::ALL as $from) {
                $this->assertSame($moves[$from] ?? null, F::next($from, $action, false), "{$action} from {$from}");
            }
        }
        $this->assertNull(F::next(F::REQUESTED, 'teleport', false));
    }

    public function test_an_ultrasound_demo_waits_for_pcpndt_after_approval(): void
    {
        $this->assertSame(F::PCPNDT_PENDING, F::next(F::REQUESTED, 'approve', true));
        $this->assertSame(F::APPROVED, F::next(F::PCPNDT_PENDING, 'clear_pcpndt', true));
        $this->assertNull(F::next(F::PCPNDT_PENDING, 'dispatch', true)); // not before Regulatory clears it
    }

    public function test_who_may_act(): void
    {
        $this->assertTrue(F::mayAct('approve', [Role::DemoApprover], false));
        $this->assertTrue(F::mayAct('approve', [Role::Rm, Role::DemoApprover], true)); // an RM who is also Demo Approver
        $this->assertFalse(F::mayAct('approve', [Role::Exec], true));
        $this->assertFalse(F::mayAct('reject', [Role::Nsm], true));

        $this->assertTrue(F::mayAct('cancel', [Role::Exec], true));
        $this->assertTrue(F::mayAct('cancel', [Role::DemoApprover], false));
        $this->assertFalse(F::mayAct('cancel', [Role::Exec], false));      // someone else's demo

        $this->assertTrue(F::mayAct('extend', [Role::Exec], true));
        $this->assertFalse(F::mayAct('extend', [Role::DemoApprover], false));
        $this->assertTrue(F::mayAct('decide_extension', [Role::DemoApprover], false));
        $this->assertFalse(F::mayAct('decide_extension', [Role::Exec], true));

        $this->assertTrue(F::mayAct('clear_pcpndt', [Role::Regulatory], false));
        $this->assertFalse(F::mayAct('clear_pcpndt', [Role::Warehouse], false));
        $this->assertTrue(F::mayAct('dispatch', [Role::Warehouse], false));
        $this->assertTrue(F::mayAct('arrive', [Role::ClinicalApps], false));
        $this->assertTrue(F::mayAct('return', [Role::Warehouse], false));
        $this->assertFalse(F::mayAct('return', [Role::ClinicalApps], false));
        $this->assertTrue(F::mayAct('feedback', [Role::ClinicalApps], false));
        $this->assertTrue(F::mayAct('close', [Role::Exec], true));

        $this->assertFalse(F::mayAct('cancel', [Role::Admin], true));
        $this->assertFalse(F::mayAct('teleport', [Role::DemoApprover], true));
    }

    public function test_extension_rules(): void
    {
        $this->assertSame([], F::extensionProblems(F::AT_SITE, '2027-01-14', '2027-01-17', false));
        $this->assertSame([
            'Only a booked demo that has not come back can be extended.',
            'An extension is already waiting for approval.',
            'The new end date must be after the current end date.',
        ], F::extensionProblems(F::RETURNED, '2027-01-14', '2027-01-14', true));
    }

    public function test_labels(): void
    {
        $this->assertSame('PCPNDT pending', F::label(F::PCPNDT_PENDING));
        $this->assertSame('Feedback done', F::label(F::FEEDBACK_DONE));
        $this->assertSame('At site', F::label(F::AT_SITE));
        $this->assertSame('X', F::label('X'));
        foreach (self::ALL as $s) {
            $this->assertNotSame($s, F::label($s));
        }
    }
}
