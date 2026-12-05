<?php

namespace Tests\Unit\Domain;

use App\Domain\Posting\Reconciliation;
use PHPUnit\Framework\TestCase;

class ReconciliationTest extends TestCase
{
    public function test_a_posted_document_against_sap(): void
    {
        $ok = ['key' => '501', 'cancelled' => false, 'total' => 100000.0];
        $this->assertNull(Reconciliation::posted('501', 100000.0, $ok));
        $this->assertNull(Reconciliation::posted('501', 100000.9, $ok));            // rounding
        $this->assertNull(Reconciliation::posted('501', null, $ok));                // nothing to compare
        $this->assertNull(Reconciliation::posted('C1', 5.0, ['key' => 'C1', 'cancelled' => false, 'total' => null]));
        $this->assertSame(Reconciliation::MISSING, Reconciliation::posted('501', 1.0, null));
        $this->assertSame(Reconciliation::OTHER_NUMBER, Reconciliation::posted('502', 100000.0, $ok));
        $this->assertSame(Reconciliation::CANCELLED, Reconciliation::posted('501', 100000.0, [...$ok, 'cancelled' => true]));
        $this->assertSame(Reconciliation::TOTAL, Reconciliation::posted('501', 100001.5, $ok));
    }

    public function test_what_is_not_posted(): void
    {
        $this->assertSame(Reconciliation::FAILED, Reconciliation::unposted('failed', 1, 60));
        $this->assertSame(Reconciliation::STUCK, Reconciliation::unposted('pending', 60, 60));
        $this->assertSame(Reconciliation::STUCK, Reconciliation::unposted('posting', 90, 60));
        $this->assertNull(Reconciliation::unposted('pending', 59, 60));
        $this->assertNull(Reconciliation::unposted('posted', 900, 60));
    }

    public function test_unknown_ids(): void
    {
        $this->assertSame(['c'], Reconciliation::unknown(['a', 'c', 'c'], ['a', 'b']));
        $this->assertSame([], Reconciliation::unknown([], ['a']));
    }

    public function test_summary(): void
    {
        $this->assertSame('All 128 postings checked match SAP.', Reconciliation::summary(128, []));
        $this->assertSame('The posting checked matches SAP.', Reconciliation::summary(1, []));
        $this->assertSame('1 difference in 1 posting: 1 cancelled in SAP.', Reconciliation::summary(1, [Reconciliation::CANCELLED => 1]));
        $this->assertSame('3 differences in 40 postings: 1 posted, but not found in SAP; 2 total differs from SAP.', Reconciliation::summary(40, [Reconciliation::TOTAL => 2, Reconciliation::MISSING => 1]));
    }
}
