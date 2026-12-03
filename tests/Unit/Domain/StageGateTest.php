<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Opportunities\Stage;
use App\Domain\Opportunities\StageGate;
use PHPUnit\Framework\TestCase;

class StageGateTest extends TestCase
{
    /** An opportunity with everything stage A needs. */
    private const A_COMPLETE = [
        'account' => true, 'contact' => true, 'principal' => true, 'bomLines' => 2, 'value' => 7630000, 'closeDate' => true,
    ];

    public function test_moves_for_a_sales_exec(): void
    {
        $expected = [
            'A' => ['B', 'C', 'E'],
            'B' => ['C', 'E'],
            'C' => ['D', 'E'],
            'D' => ['F', 'E'],
            'E' => [],
            'F' => [],
            'C1' => ['C2', 'E'],
            'C2' => ['C3', 'E'],
            'C3' => ['C4', 'E'],
            'C4' => ['C5', 'E'],
            'C5' => [],
        ];

        foreach (Stage::cases() as $from) {
            $this->assertSame($expected[$from->value], array_map(fn ($s) => $s->value, StageGate::choices($from, Role::Exec)), $from->value);
        }
    }

    public function test_only_rm_or_nsm_reopen_and_need_a_reason(): void
    {
        $this->assertSame(['A', 'B', 'C', 'D'], array_map(fn ($s) => $s->value, StageGate::choices(Stage::E, Role::Rm)));
        $this->assertSame([], StageGate::choices(Stage::F, Role::Exec));
        $this->assertSame([], StageGate::choices(Stage::A, Role::Admin));

        $this->assertSame(['Reason for reopening'], StageGate::check(Stage::E, Stage::A, Role::Rm, self::A_COMPLETE));
        $this->assertSame([], StageGate::check(Stage::E, Stage::A, Role::Rm, self::A_COMPLETE, 'Customer came back'));
    }

    public function test_a_move_not_allowed(): void
    {
        $this->assertSame(['An opportunity in A Prospect cannot move to D Negotiation.'], StageGate::check(Stage::A, Stage::D, Role::Exec, self::A_COMPLETE));
    }

    public function test_stage_a_needs_one_item_per_missing_fact(): void
    {
        $this->assertSame([
            'Account linked (with Region and Cluster)',
            'Contact linked',
            'Principal selected',
            'BOM lines with quantity',
            'Expected value and close date',
        ], StageGate::missing(Stage::A, []));

        $this->assertSame([], StageGate::missing(Stage::A, self::A_COMPLETE));
        $this->assertSame(['Expected value and close date'], StageGate::missing(Stage::A, ['value' => 0] + self::A_COMPLETE));
        $this->assertSame(['Expected value and close date'], StageGate::missing(Stage::A, ['closeDate' => false] + self::A_COMPLETE));
    }

    public function test_later_stages_keep_stage_a_complete(): void
    {
        $this->assertContains('BOM lines with quantity', StageGate::missing(Stage::C, ['bomLines' => 0, 'quotations' => 1] + self::A_COMPLETE));
    }

    public function test_demo_quotation_negotiation_and_order_gates(): void
    {
        $this->assertSame(['Approved demo booking linked'], StageGate::missing(Stage::B, self::A_COMPLETE));
        $this->assertSame([], StageGate::missing(Stage::B, ['approvedDemo' => true] + self::A_COMPLETE));

        $this->assertCount(1, StageGate::missing(Stage::C, self::A_COMPLETE));
        $this->assertSame([], StageGate::missing(Stage::C, ['quotations' => 1] + self::A_COMPLETE));

        $this->assertCount(2, StageGate::missing(Stage::D, self::A_COMPLETE));
        $this->assertSame([], StageGate::missing(Stage::D, ['approvedQuoteOrPi' => true, 'forecastStatusAll' => true] + self::A_COMPLETE));

        $this->assertSame(['Customer PO uploaded', 'SAP sales order number returned'], StageGate::missing(Stage::F, self::A_COMPLETE));
        $this->assertSame(
            ['Dealer and end user set'],
            StageGate::missing(Stage::F, ['customerPo' => true, 'sapOrder' => true, 'dealerSale' => true] + self::A_COMPLETE),
        );
        $this->assertSame([], StageGate::missing(Stage::F, ['customerPo' => true, 'sapOrder' => true, 'dealerSale' => true, 'dealerAndEndUser' => true] + self::A_COMPLETE));
    }

    public function test_lost_needs_a_reason_competitor_and_remarks_when_other(): void
    {
        $this->assertSame(['Loss reason selected'], StageGate::missing(Stage::E, []));
        $this->assertSame(['Competitor recorded'], StageGate::missing(Stage::E, ['lossReason' => 'COMPETITOR']));
        $this->assertSame([], StageGate::missing(Stage::E, ['lossReason' => 'COMPETITOR', 'competitor' => 'OLYMPUS']));
        $this->assertSame(['Remarks (loss reason is Other)'], StageGate::missing(Stage::E, ['lossReason' => 'OTHER', 'remarks' => ' ']));
        $this->assertSame([], StageGate::missing(Stage::E, ['lossReason' => 'BUDGET']));
        $this->assertSame([], StageGate::check(Stage::A, Stage::E, Role::Exec, ['lossReason' => 'BUDGET']), 'losing needs nothing from stage A');
    }

    public function test_weights_and_open_stages(): void
    {
        $this->assertSame(0.3, Stage::B->weight());
        $this->assertSame(0.5, Stage::C->weight());
        $this->assertSame(0.7, Stage::D->weight());
        $this->assertSame(0.0, Stage::E->weight());
        $this->assertFalse(Stage::E->isOpen());
        $this->assertFalse(Stage::F->isOpen());
        $this->assertSame(['A', 'B', 'C', 'D'], array_map(fn ($s) => $s->value, Stage::open()));
    }
}
