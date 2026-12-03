<?php

namespace Tests\Unit\Domain;

use App\Domain\Dealers\DealerRequests as D;
use PHPUnit\Framework\TestCase;

class DealerRequestsTest extends TestCase
{
    public function test_secondary_sale_rules(): void
    {
        $this->assertNull(D::saleProblem(false, null, 5.0, null, 'C07554', false), 'consumables: any whole quantity, no serial');
        $this->assertSame('Quantity must be a whole number above 0.', D::saleProblem(false, null, 0.0, null, 'C07554', false));
        $this->assertSame('Quantity must be a whole number above 0.', D::saleProblem(false, null, 1.5, null, 'C07554', false));
        $this->assertNull(D::saleProblem(true, '1631422', 1.0, 'C07554', 'C07554', false));
        $this->assertSame('This item is serial-tracked: give its serial.', D::saleProblem(true, ' ', 1.0, null, 'C07554', false));
        $this->assertSame('Report a serial-tracked item one unit, one serial, at a time.', D::saleProblem(true, '1631422', 2.0, 'C07554', 'C07554', false));
        $this->assertSame('SAP has no unit with this serial. Check it.', D::saleProblem(true, '999', 1.0, null, 'C07554', false));
        $this->assertSame('This serial was not delivered to you.', D::saleProblem(true, '1631422', 1.0, 'C00100', 'C07554', false));
        $this->assertSame('This serial has been reported already.', D::saleProblem(true, '1631422', 1.0, 'C07554', 'C07554', true));
    }

    public function test_service_request_moves(): void
    {
        $this->assertSame([D::IN_PROGRESS, D::RESOLVED], D::serviceMoves(D::OPEN, false));
        $this->assertSame([D::RESOLVED], D::serviceMoves(D::IN_PROGRESS, false));
        $this->assertSame([D::CLOSED, D::IN_PROGRESS], D::serviceMoves(D::RESOLVED, false));
        $this->assertSame([], D::serviceMoves(D::CLOSED, false));
        $this->assertSame([D::CLOSED, D::OPEN], D::serviceMoves(D::RESOLVED, true), 'the dealer confirms or reopens');
        $this->assertSame([], D::serviceMoves(D::OPEN, true));

        $this->assertNull(D::serviceProblem(D::OPEN, D::IN_PROGRESS, false, null));
        $this->assertSame('Say what was done to resolve it.', D::serviceProblem(D::IN_PROGRESS, D::RESOLVED, false, ''));
        $this->assertNull(D::serviceProblem(D::IN_PROGRESS, D::RESOLVED, false, 'Replaced the light cable'));
        $this->assertSame('Say what is still wrong.', D::serviceProblem(D::RESOLVED, D::OPEN, true, null));
        $this->assertSame('This request cannot move from Open to Closed.', D::serviceProblem(D::OPEN, D::CLOSED, true, null));
    }

    public function test_response_time_and_labels(): void
    {
        $this->assertTrue(D::overdue(D::OPEN, '2026-12-03 10:00:00', '2026-12-03 10:00:01'));
        $this->assertFalse(D::overdue(D::OPEN, '2026-12-03 10:00:00', '2026-12-03 09:59:59'));
        $this->assertFalse(D::overdue(D::IN_PROGRESS, '2026-12-01 10:00:00', '2026-12-03 10:00:00'), 'being worked on');
        $this->assertSame('Waiting for verification', D::label(D::SUBMITTED));
        $this->assertSame('In progress', D::label(D::IN_PROGRESS));
    }
}
