<?php

namespace Tests\Unit\Domain;

use App\Domain\Accounts\TaxIds as T;
use App\Domain\Orders\OrderRules as O;
use PHPUnit\Framework\TestCase;

class OrderRulesTest extends TestCase
{
    public function test_pan_format(): void
    {
        $this->assertTrue(T::panValid('AABCL1234B'));
        $this->assertTrue(T::panValid('ABCPK1234Z'), 'P: a person');
        $this->assertFalse(T::panValid('AABXL1234B'), 'X is no holder type');
        $this->assertFalse(T::panValid('aabcl1234b'));
        $this->assertFalse(T::panValid('AABCL123B'));
        $this->assertFalse(T::panValid(null));
    }

    public function test_gstin_check_character(): void
    {
        $first14 = '36AABCL1234B1Z';
        $gstin = $first14.T::checkChar($first14);
        $this->assertTrue(T::gstinValid($gstin));
        $this->assertSame('AABCL1234B', T::panOfGstin($gstin));

        // a published example GSTIN: 27AAPFU0939F1ZV
        $this->assertTrue(T::gstinValid('27AAPFU0939F1ZV'));
        $this->assertFalse(T::gstinValid('27AAPFU0939F1ZW'), 'wrong check character');
        $this->assertFalse(T::gstinValid('99AAPFU0939F1ZV'), 'no state 99');
        $this->assertFalse(T::gstinValid('27AAXFU0939F1ZV'), 'the PAN inside is not a PAN');
        $this->assertFalse(T::gstinValid('27AAPFU0939F1YV'), '14th character must be Z');
        $this->assertFalse(T::gstinValid('UN_REGSTD_PARTY'));
        $this->assertFalse(T::gstinValid(null));
    }

    public function test_po_value_within_tolerance_of_the_pi(): void
    {
        $this->assertNull(O::poProblem(1000000.0, 1000000.0, 1.0));
        $this->assertNull(O::poProblem(1009999.0, 1000000.0, 1.0));
        $this->assertNull(O::poProblem(990000.0, 1000000.0, 1.0), 'exactly 1% under');
        $this->assertSame('The PO value differs from the Proforma Invoice by 2.0%; at most 1% is allowed. Revise the PI, or ask the customer to correct the PO.', O::poProblem(980000.0, 1000000.0, 1.0));
        $this->assertStringContainsString('at most 0.5% is allowed', O::poProblem(1010000.0, 1000000.0, 0.5));
        $this->assertSame('The Proforma Invoice has no value.', O::poProblem(1.0, 0.0, 1.0));
    }

    public function test_credit_hold_on_invoices_overdue_too_long(): void
    {
        $inv = [
            ['docNum' => 1, 'due' => '2026-08-01', 'balance' => 49737.0],   // 124 days
            ['docNum' => 2, 'due' => '2026-09-05', 'balance' => 1000.0],    // 89 days
            ['docNum' => 3, 'due' => '2026-12-20', 'balance' => 5000.0],    // not due
            ['docNum' => 4, 'due' => '2026-01-01', 'balance' => 0.0],       // paid
        ];
        $this->assertSame([['docNum' => 1, 'days' => 124, 'balance' => 49737.0]], O::overdue($inv, '2026-12-03', 90));
        $this->assertCount(2, O::overdue($inv, '2026-12-03', 30));
        $this->assertSame([], O::overdue([], '2026-12-03', 90));
    }

    public function test_where_an_order_request_stands(): void
    {
        $this->assertSame(O::CUSTOMER_PENDING, O::next(false, true, false), 'a customer first, whatever else');
        $this->assertSame(O::CREDIT_HOLD, O::next(true, true, false));
        $this->assertSame(O::QUEUED, O::next(true, true, true), 'Finance released the hold');
        $this->assertSame(O::QUEUED, O::next(true, false, false));
        $this->assertSame('On credit hold', O::label(O::CREDIT_HOLD));
        $this->assertSame('Not yet posted', O::label(O::QUEUED));
    }
}
