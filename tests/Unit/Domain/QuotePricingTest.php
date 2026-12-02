<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Quotations\ApprovalRoute;
use App\Domain\Quotations\LinePrice;
use App\Domain\Quotations\QuoteCategory;
use PHPUnit\Framework\TestCase;

class QuotePricingTest extends TestCase
{
    /** Richard Wolf, docs/SPEC.md section 4.3 */
    private function rw(): array
    {
        return [
            ['upTo' => 15.0, 'approver' => null],
            ['upTo' => 30.0, 'approver' => Role::Rm],
            ['upTo' => null, 'approver' => Role::Support],
        ];
    }

    private function line(float $discount, float $belowMsp = 0): array
    {
        return ['discountPercent' => $discount, 'belowMspPercent' => $belowMsp];
    }

    public function test_line_prices_round_to_the_paisa(): void
    {
        $p = LinePrice::of(100000, 12, 2);
        $this->assertSame(88000.0, $p->netUnit);
        $this->assertSame(12000.0, $p->discountAmount);
        $this->assertSame(176000.0, $p->netTotal);
        $this->assertSame(200000.0, $p->mrpTotal);

        $q = LinePrice::of(99999.99, 12.345, 1);
        $this->assertSame(12.35, $q->discountPercent);
        $this->assertSame(87649.99, $q->netUnit); // 99,999.99 × 0.8765 = 87,649.991
    }

    public function test_discount_is_kept_between_0_and_100(): void
    {
        $this->assertSame(100000.0, LinePrice::of(100000, -5, 1)->netUnit);
        $this->assertSame(0.0, LinePrice::of(100000, 140, 1)->netUnit);
    }

    public function test_below_msp_and_margin(): void
    {
        $p = LinePrice::of(60000, 22, 1); // net 46,800
        $this->assertSame(2.5, $p->belowMspPercent(48000));
        $this->assertSame(0.0, $p->belowMspPercent(46800));
        $this->assertSame(0.0, $p->belowMspPercent(null));
        $this->assertSame(23.1, $p->marginPercent(36000));
        $this->assertNull($p->marginPercent(null));
    }

    public function test_bands(): void
    {
        $this->assertNull(ApprovalRoute::bandApprover(0, $this->rw()));
        $this->assertNull(ApprovalRoute::bandApprover(15, $this->rw()));
        $this->assertSame(Role::Rm, ApprovalRoute::bandApprover(15.01, $this->rw()));
        $this->assertSame(Role::Rm, ApprovalRoute::bandApprover(30, $this->rw()));
        $this->assertSame(Role::Support, ApprovalRoute::bandApprover(30.01, $this->rw()));

        $capped = [['upTo' => 10.0, 'approver' => null], ['upTo' => 20.0, 'approver' => Role::Rm]];
        $this->assertSame(Role::Rm, ApprovalRoute::bandApprover(25, $capped), 'above the last limit: top band');
    }

    public function test_no_discount_needs_no_approval(): void
    {
        $r = ApprovalRoute::for([$this->line(0), $this->line(10)], $this->rw(), 5);
        $this->assertSame([], $r['steps']);
        $this->assertNull($r['blocked']);
        $this->assertSame('No approval needed', ApprovalRoute::describe($r['steps']));
    }

    public function test_the_highest_band_across_lines_decides(): void
    {
        $this->assertSame([Role::Rm], ApprovalRoute::for([$this->line(12), $this->line(22)], $this->rw(), 5)['steps']);
        $this->assertSame([Role::Support], ApprovalRoute::for([$this->line(22), $this->line(35)], $this->rw(), 5)['steps']);
    }

    public function test_below_msp_goes_to_the_rm_and_beyond_the_limit_to_the_nsm(): void
    {
        $within = ApprovalRoute::for([$this->line(12, 3.0)], $this->rw(), 5);
        $this->assertSame([Role::Rm], $within['steps']);
        $this->assertSame([0], $within['mspLines']);
        $this->assertSame('RM · Final: RM', ApprovalRoute::describe($within['steps']));

        $beyond = ApprovalRoute::for([$this->line(12, 2.0), $this->line(12, 7.5)], $this->rw(), 5);
        $this->assertSame([Role::Rm, Role::Nsm], $beyond['steps']);
        $this->assertSame([1], $beyond['beyondRmLimit']);
        $this->assertSame('RM → NSM · Final: NSM', ApprovalRoute::describe($beyond['steps']));
    }

    public function test_support_band_and_msp_together(): void
    {
        $r = ApprovalRoute::for([$this->line(35, 8)], $this->rw(), 5);
        $this->assertSame([Role::Rm, Role::Support, Role::Nsm], $r['steps']);
        $this->assertSame('RM → Sales Support → NSM · Final: NSM', ApprovalRoute::describe($r['steps']));
    }

    public function test_a_principal_without_bands_blocks_discounts_only(): void
    {
        $blocked = ApprovalRoute::for([$this->line(5)], [], 5);
        $this->assertNotNull($blocked['blocked']);
        $this->assertSame([], $blocked['steps']);

        $this->assertNull(ApprovalRoute::for([$this->line(0)], [], 5)['blocked'], 'MRP quotes need no bands');
    }

    public function test_a_pi_needs_an_approved_discounted_quote_first(): void
    {
        $this->assertSame([QuoteCategory::Budgetary, QuoteCategory::Discounted], QuoteCategory::allowedNext(false));
        $this->assertContains(QuoteCategory::ProformaInvoice, QuoteCategory::allowedNext(true));
        $this->assertSame('Discounted Quote 2', QuoteCategory::Discounted->label(2));
    }
}
