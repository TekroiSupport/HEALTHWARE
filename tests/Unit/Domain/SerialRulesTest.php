<?php

namespace Tests\Unit\Domain;

use App\Domain\Dealers\SerialRules as S;
use PHPUnit\Framework\TestCase;

class SerialRulesTest extends TestCase
{
    public function test_allocation_never_exceeds_what_is_linked(): void
    {
        $this->assertNull(S::allocationProblem('HWPL20417', 'HWPL20417', 2.0, 1.0, false));
        $this->assertSame('All 2 linked to this end-user PO have serials.', S::allocationProblem('HWPL20417', 'HWPL20417', 2.0, 2.0, false));
        $this->assertSame('This end-user PO is not linked to the order for this item.', S::allocationProblem('HWPL20417', 'HWPL20417', 0.0, 0.0, false));
        $this->assertSame('The serial is of another item.', S::allocationProblem('HWPL20417', 'HWPL08939', 2.0, 0.0, false));
        $this->assertSame('This serial is allocated already.', S::allocationProblem('HWPL20417', 'HWPL20417', 2.0, 0.0, true));
    }

    public function test_installation_dates(): void
    {
        $this->assertNull(S::installationProblem('2026-12-01', '2026-12-03', '2026-12-03', false));
        $this->assertNull(S::installationProblem('2026-12-01', '2026-12-01', '2026-12-03', false), 'installed the day it arrived');
        $this->assertSame('The installation date cannot be in the future.', S::installationProblem('2026-12-01', '2026-12-04', '2026-12-03', false));
        $this->assertSame('The installation date is before the delivery (01 Dec 2026).', S::installationProblem('2026-12-01', '2026-11-30', '2026-12-03', false));
        $this->assertSame('This unit is recorded as installed already.', S::installationProblem('2026-12-01', '2026-12-02', '2026-12-03', true));
    }

    public function test_placeholder_serials(): void
    {
        foreach (['.-', '1', '2', '1---', '', '--', '  '] as $s) {
            $this->assertTrue(S::looksLikePlaceholder($s), "'{$s}'");
        }
        foreach (['1101197602', '1631422', 'SN-AX93', 'A1'] as $s) {
            $this->assertFalse(S::looksLikePlaceholder($s), $s);
        }
    }
}
