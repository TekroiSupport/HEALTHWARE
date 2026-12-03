<?php

namespace Tests\Unit\Domain;

use App\Domain\Audit\AuditDiff;
use App\Domain\Identity\Role;
use App\Domain\Identity\UserRules;
use App\Domain\Lookups\LookupList;
use PHPUnit\Framework\TestCase;

class AdminRulesTest extends TestCase
{
    public function test_the_audit_keeps_only_what_changed_and_never_secrets(): void
    {
        $d = AuditDiff::changes(
            ['name' => 'Anand', 'role' => 'EXEC', 'clusters' => ['Pune', 'Hyderabad'], 'sap_slp_code' => '173', 'manager' => null, 'password' => 'old-hash'],
            ['name' => 'Anand', 'role' => 'RM', 'clusters' => ['Hyderabad', 'Pune'], 'sap_slp_code' => 173, 'manager' => '', 'password' => 'new-hash', 'active' => false],
        );
        $this->assertSame(['old' => ['role' => 'EXEC', 'password' => '••••', 'active' => null], 'new' => ['role' => 'RM', 'password' => '(changed)', 'active' => false]], $d);
        // a mobile number stays as it was written
        $this->assertSame(['old' => ['mobile' => null], 'new' => ['mobile' => '+919848077001']], AuditDiff::changes([], ['mobile' => '+919848077001']));
        $this->assertSame(['old' => [], 'new' => []], AuditDiff::changes(['a' => 1], ['a' => '1']));
        $this->assertSame('role: EXEC → RM · active: yes → no · regions: — → South, West', AuditDiff::summary(['role' => 'EXEC', 'active' => true, 'regions' => []], ['role' => 'RM', 'active' => false, 'regions' => ['South', 'West']]));
        $this->assertSame('label: — → Nearby', AuditDiff::summary([], ['label' => 'Nearby']));
    }

    public function test_territory_by_role(): void
    {
        $this->assertSame([], UserRules::territoryProblems(Role::Rm, 1, 0));
        $this->assertSame(['regions' => 'Choose the regions the RM covers.'], UserRules::territoryProblems(Role::Rm, 0, 0));
        $this->assertSame(['clusters' => 'A Regional Manager covers regions, not clusters.'], UserRules::territoryProblems(Role::Rm, 1, 2));
        $this->assertSame([], UserRules::territoryProblems(Role::Exec, 0, 2));
        $this->assertSame([], UserRules::territoryProblems(Role::ClinicalApps, 0, 1));
        $this->assertSame(['clusters' => 'Choose the clusters they cover.'], UserRules::territoryProblems(Role::Exec, 0, 0));
        $this->assertSame(['regions'], array_keys(UserRules::territoryProblems(Role::Exec, 1, 1)));
        $this->assertSame([], UserRules::territoryProblems(Role::Nsm, 0, 0));
        $this->assertSame(['regions' => 'National Sales Manager sees every region; no territory to set.'], UserRules::territoryProblems(Role::Nsm, 1, 0));
    }

    public function test_what_admin_may_change(): void
    {
        $this->assertSame([], UserRules::changeProblems(false, true, false, Role::Exec, Role::Exec, 0));
        $this->assertSame(['active' => 'You cannot switch yourself off.'], UserRules::changeProblems(true, true, false, Role::Admin, Role::Admin, 0));
        $this->assertSame(['role' => 'You cannot change your own role.'], UserRules::changeProblems(true, true, true, Role::Admin, Role::Nsm, 0));
        $this->assertSame(['active' => '3 active people report to this user. Give them another manager first.'], UserRules::changeProblems(false, true, false, Role::Rm, Role::Rm, 3));
        $this->assertSame(['active' => '1 active person reports to this user. Give them another manager first.'], UserRules::changeProblems(false, true, false, Role::Rm, Role::Rm, 1));
        $this->assertSame(['role' => 'People report to this user; a Sales Exec cannot be their manager.'], UserRules::changeProblems(false, true, true, Role::Rm, Role::Exec, 2));
        $this->assertSame([], UserRules::changeProblems(false, true, true, Role::Rm, Role::Nsm, 2));
        $this->assertSame([], UserRules::changeProblems(false, false, false, Role::Rm, Role::Rm, 2), 'already off');
    }

    public function test_which_picklist_values_admin_may_retire_or_add(): void
    {
        $this->assertTrue(LookupList::LibraryType->fixed());
        $this->assertTrue(LookupList::QuoteCategory->fixed());
        $this->assertFalse(LookupList::LeadSource->fixed());
        $this->assertSame(array_keys(LookupList::LeadStatus->defaults()), LookupList::LeadStatus->lockedCodes());
        $this->assertSame(['NONE', 'CALL', 'VISIT', 'DEMO'], LookupList::NextAction->lockedCodes());
        $this->assertContains('SITE_VISIT', LookupList::ActivityType->lockedCodes());
        $this->assertSame([], LookupList::Competitor->lockedCodes());
        $this->assertSame('Unplanned visit reason', LookupList::UnplannedVisitReason->title());
    }
}
