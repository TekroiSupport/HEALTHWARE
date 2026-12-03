<?php

namespace Tests\Unit\Domain;

use App\Domain\Dealers\DealerLinks as L;
use App\Domain\Dealers\DealerOrderRules as R;
use App\Domain\Identity\Role;
use PHPUnit\Framework\TestCase;

class DealerRulesTest extends TestCase
{
    public function test_who_approves(): void
    {
        $ok = [['price' => 900.0, 'msp' => 850.0], ['price' => 100.0, 'msp' => null]];
        $below = [['price' => 800.0, 'msp' => 850.0]];
        $this->assertSame(Role::Rm, R::approver($ok, Role::Exec));
        $this->assertSame(Role::Nsm, R::approver($below, Role::Exec), 'below MSP');
        $this->assertSame(Role::Nsm, R::approver($ok, Role::Rm), 'the RM raised it');
        $this->assertSame(Role::Nsm, R::approver($ok, Role::Nsm));

        $this->assertTrue(R::mayDecide(Role::Rm, Role::Rm, true, false));
        $this->assertFalse(R::mayDecide(Role::Rm, Role::Rm, false, false), 'not their team');
        $this->assertFalse(R::mayDecide(Role::Rm, Role::Nsm, true, false), 'needs the NSM');
        $this->assertTrue(R::mayDecide(Role::Nsm, Role::Rm, false, false));
        $this->assertFalse(R::mayDecide(Role::Nsm, Role::Nsm, false, true), 'nobody approves their own order');
        $this->assertFalse(R::mayDecide(Role::Exec, Role::Rm, true, false));
    }

    public function test_line_problems(): void
    {
        $line = fn (array $o) => [...['quantity' => 2.0, 'price' => 900.0, 'mrp' => 1000.0, 'endUserPrice' => null], ...$o];
        $this->assertSame([], R::lineProblems([$line([]), $line(['endUserPrice' => 950.0]), $line(['mrp' => 0.0, 'price' => 5000.0])]));
        $this->assertSame([
            0 => 'Quantity must be a whole number above 0.',
            1 => 'Quantity must be a whole number above 0.',
            2 => 'Set the dealer price.',
            3 => 'The dealer price is above MRP.',
            4 => 'The end-user price is below the dealer price.',
        ], R::lineProblems([$line(['quantity' => 0.0]), $line(['quantity' => 1.5]), $line(['price' => 0.0]), $line(['price' => 1001.0]), $line(['endUserPrice' => 899.0])]));
    }

    public function test_statuses(): void
    {
        $this->assertTrue(R::editable(R::RETURNED));
        $this->assertFalse(R::editable(R::PENDING));
        foreach ([R::PENDING, R::RETURNED, R::CREDIT_HOLD, R::QUEUED] as $s) {
            $this->assertTrue(R::linkable($s), $s);
        }
        $this->assertFalse(R::linkable(R::REJECTED));
        $this->assertSame('Returned for correction', R::label(R::RETURNED));
        $this->assertSame('Not yet posted', R::label(R::QUEUED));
        $this->assertSame('Ordered', R::label(R::ORDERED));
    }

    public function test_linked_quantity_never_exceeds_the_dealer_order(): void
    {
        $order = ['item' => 'HWPL20354', 'quantity' => 10.0, 'linked' => 6.0, 'status' => R::QUEUED, 'dealer' => 'C07554'];
        $po = ['item' => 'HWPL20354', 'quantity' => 5.0, 'linked' => 0.0, 'dealer' => 'C07554'];

        $this->assertNull(L::problem(4.0, $order, $po), 'exactly what is left');
        $this->assertSame('Only 4 left on the dealer order line.', L::problem(5.0, $order, $po));
        $this->assertSame('Only 2 of the end-user PO line is still unlinked.', L::problem(3.0, [...$order, 'linked' => 0.0], [...$po, 'linked' => 3.0]));
        $this->assertSame('Link a whole quantity above 0.', L::problem(0.0, $order, $po));
        $this->assertSame('Link a whole quantity above 0.', L::problem(1.5, $order, $po));
        $this->assertSame('The items differ.', L::problem(1.0, $order, [...$po, 'item' => 'HWPL99999']));
        $this->assertSame('This order is for another dealer.', L::problem(1.0, $order, [...$po, 'dealer' => 'C00001']));
        $this->assertSame('A rejected dealer order cannot be linked.', L::problem(1.0, [...$order, 'status' => R::REJECTED], $po));
        $this->assertSame(4.0, L::remaining(10.0, 6.0));
        $this->assertSame(0.0, L::remaining(10.0, 12.0));
    }
}
