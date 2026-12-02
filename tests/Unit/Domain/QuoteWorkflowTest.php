<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Quotations\QuoteWorkflow as W;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QuoteWorkflowTest extends TestCase
{
    public function test_only_drafts_and_sent_back_versions_are_editable(): void
    {
        foreach ([W::DRAFT, W::SENT_BACK] as $s) {
            $this->assertTrue(W::editable($s), $s);
        }
        foreach ([W::PENDING, W::APPROVED, W::ISSUED, W::REJECTED, W::SUPERSEDED, W::EXPIRED, W::ACCEPTED] as $s) {
            $this->assertFalse(W::editable($s), $s);
        }
    }

    public function test_submit_problems(): void
    {
        $this->assertSame([], W::submitProblems(W::DRAFT, 2, null, 0));
        $this->assertSame([], W::submitProblems(W::SENT_BACK, 2, null, 0));
        $this->assertSame([
            'Only a draft or a sent-back version can be submitted.',
            'Add at least one line.',
            'Bands missing.',
            'Give a reason for every line below MSP (2 missing).',
        ], W::submitProblems(W::ISSUED, 0, 'Bands missing.', 2));
    }

    public function test_no_route_means_approved_at_once(): void
    {
        $this->assertSame(['status' => W::APPROVED, 'step' => null], W::afterSubmit([]));
        $this->assertSame(['status' => W::PENDING, 'step' => Role::Rm], W::afterSubmit([Role::Rm, Role::Nsm]));
    }

    public function test_approvals_walk_the_steps(): void
    {
        $steps = [Role::Rm, Role::Support, Role::Nsm];

        $this->assertSame(['status' => W::PENDING, 'step' => Role::Support, 'steps' => $steps], W::decide($steps, Role::Rm, 'approve'));
        $this->assertSame(['status' => W::PENDING, 'step' => Role::Nsm, 'steps' => $steps], W::decide($steps, Role::Support, 'approve'));
        $this->assertSame(['status' => W::APPROVED, 'step' => null, 'steps' => $steps], W::decide($steps, Role::Nsm, 'approve'));
    }

    public function test_reject_and_send_back_end_the_round_at_any_step(): void
    {
        $steps = [Role::Rm, Role::Nsm];
        $this->assertSame(W::REJECTED, W::decide($steps, Role::Nsm, 'reject')['status']);
        $this->assertSame(W::SENT_BACK, W::decide($steps, Role::Rm, 'send_back')['status']);
        $this->assertNull(W::decide($steps, Role::Rm, 'send_back')['step']);
    }

    public function test_the_rm_forwards_to_the_nsm(): void
    {
        $this->assertSame(['status' => W::PENDING, 'step' => Role::Nsm, 'steps' => [Role::Rm, Role::Nsm]], W::decide([Role::Rm], Role::Rm, 'forward'));
        $this->assertSame([Role::Rm, Role::Nsm], W::decide([Role::Rm, Role::Nsm], Role::Rm, 'forward')['steps'], 'NSM not added twice');

        $this->expectException(InvalidArgumentException::class);
        W::decide([Role::Rm, Role::Nsm], Role::Nsm, 'forward');
    }

    public function test_remarks_are_needed_for_everything_but_approve(): void
    {
        $this->assertFalse(W::needsRemarks('approve'));
        foreach (['reject', 'send_back', 'forward'] as $a) {
            $this->assertTrue(W::needsRemarks($a), $a);
        }
    }

    public function test_expiry_is_inclusive_of_the_valid_until_date(): void
    {
        $this->assertFalse(W::expired(W::ISSUED, '2026-12-31', '2026-12-31'));
        $this->assertTrue(W::expired(W::ISSUED, '2026-12-31', '2027-01-01'));
        $this->assertFalse(W::expired(W::APPROVED, '2026-01-01', '2027-01-01'));
        $this->assertFalse(W::expired(W::ISSUED, null, '2027-01-01'));
    }

    public function test_labels(): void
    {
        $this->assertSame('Pending RM', W::label(W::PENDING, Role::Rm));
        $this->assertSame('Pending NSM', W::label(W::PENDING, Role::Nsm));
        $this->assertSame('Pending Sales Support', W::label(W::PENDING, Role::Support));
        $this->assertSame('Sent back', W::label(W::SENT_BACK, null));
    }
}
