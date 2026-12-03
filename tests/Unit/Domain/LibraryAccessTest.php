<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Library\LibraryAccess as L;
use PHPUnit\Framework\TestCase;

class LibraryAccessTest extends TestCase
{
    public function test_who_sees_what(): void
    {
        // Sales Execs and above see price lists (MRP and MSP) and competitor sheets; not the dealers' transfer prices
        foreach ([Role::Exec, Role::Rm, Role::Nsm, Role::Finance, Role::Purchase] as $r) {
            $this->assertTrue(L::canSee($r, L::PRICE_LIST), $r->value);
            $this->assertTrue(L::canSee($r, L::COMPETITOR_SHEET), $r->value);
            $this->assertTrue(L::canSee($r, L::TENDER_TEMPLATE), $r->value);
            $this->assertFalse(L::canSee($r, L::DEALER_PRICE_LIST), $r->value);
        }
        // dealers: their transfer prices, never price lists with MSP, competitor sheets or tender templates
        $this->assertSame([L::BROCHURE, L::SPEC_SHEET, L::CLINICAL_PAPER, L::DEMO_VIDEO, L::TRAINING, L::DEALER_PRICE_LIST], L::typesFor(Role::Dealer));
        // Clinical Apps see the clinical material (the prototype's empty library is a bug)
        $this->assertSame([L::BROCHURE, L::SPEC_SHEET, L::CLINICAL_PAPER, L::DEMO_VIDEO, L::TRAINING], L::typesFor(Role::ClinicalApps));
        foreach ([Role::DemoApprover, Role::Warehouse, Role::Regulatory] as $r) {
            $this->assertFalse(L::canSee($r, L::PRICE_LIST), $r->value);
            $this->assertTrue(L::canSee($r, L::SPEC_SHEET), $r->value);
        }
        // those who keep the Library see everything
        foreach ([Role::Admin, Role::Marketing, Role::Support] as $r) {
            $this->assertTrue(L::mayManage($r), $r->value);
            $this->assertSame(L::TYPES, L::typesFor($r), $r->value);
        }
        foreach ([Role::Exec, Role::Rm, Role::Nsm, Role::ClinicalApps, Role::Dealer, Role::Finance] as $r) {
            $this->assertFalse(L::mayManage($r), $r->value);
        }
    }

    public function test_what_is_shared_and_by_whom(): void
    {
        foreach ([L::BROCHURE, L::SPEC_SHEET, L::CLINICAL_PAPER, L::DEMO_VIDEO] as $t) {
            $this->assertTrue(L::shareable($t), $t);
        }
        foreach ([L::PRICE_LIST, L::DEALER_PRICE_LIST, L::COMPETITOR_SHEET, L::TENDER_TEMPLATE, L::TRAINING] as $t) {
            $this->assertFalse(L::shareable($t), $t);
        }
        $this->assertTrue(L::mayShare(Role::Exec));
        $this->assertTrue(L::mayShare(Role::ClinicalApps));
        $this->assertFalse(L::mayShare(Role::Admin));
        $this->assertFalse(L::mayShare(Role::Dealer));
        $this->assertFalse(L::mayShare(Role::Finance));
    }

    public function test_sharing_needs_consent_and_a_contact(): void
    {
        $ok = ['whatsapp' => true, 'email' => false];
        $this->assertSame([], L::shareProblems(L::BROCHURE, 'whatsapp', $ok, true));
        $this->assertSame(['item' => 'This kind of item is for Healthware only and is never shared.'], L::shareProblems(L::PRICE_LIST, 'whatsapp', $ok, true));
        $this->assertSame(['channel' => 'The doctor has not agreed to email. Record their consent first.'], L::shareProblems(L::BROCHURE, 'email', $ok, true));
        $this->assertSame(['channel' => 'The doctor has not agreed to WhatsApp. Record their consent first.'], L::shareProblems(L::BROCHURE, 'whatsapp', [], true));
        $this->assertSame(['channel' => 'The doctor has no mobile number on file.'], L::shareProblems(L::BROCHURE, 'whatsapp', $ok, false));
        $this->assertSame(['channel' => 'The doctor has no email on file.'], L::shareProblems(L::CLINICAL_PAPER, 'email', ['email' => true], false));
        $this->assertSame(['channel' => 'Choose WhatsApp or email.'], L::shareProblems(L::BROCHURE, 'sms', $ok, true));
    }

    public function test_version_labels(): void
    {
        $this->assertNull(L::versionProblem('v2', ['v1']));
        $this->assertSame('Version V1 is already there.', L::versionProblem('V1', ['v1']));
        $this->assertSame('Give the version, e.g. v2 or 2026-11.', L::versionProblem('  ', []));
    }
}
