<?php

namespace Tests\Unit\Domain;

use App\Domain\Tenders\TenderRules as T;
use PHPUnit\Framework\TestCase;

class TenderRulesTest extends TestCase
{
    private function t(array $o = []): array
    {
        return [...['stage' => T::GO, 'bid_due_on' => '2026-12-20', 'emd_status' => 'SUBMITTED', 'pending_clauses' => 0, 'clauses' => 5, 'our_rank' => null, 'our_price' => null, 'reason' => null], ...$o];
    }

    public function test_who_decides_go_no_go(): void
    {
        $this->assertSame('RM', T::approverRole(10000000, 10000000));
        $this->assertSame('NSM', T::approverRole(10000001, 10000000));
    }

    public function test_compliance_and_the_checklist(): void
    {
        $c = T::compliance([T::COMPLIED, T::COMPLIED, T::COMPLIED, T::COMPLIED, T::DEVIATION]);
        $this->assertSame(['total' => 5, 'complied' => 4, 'deviation' => 1, 'notComplied' => 0, 'pending' => 0, 'percent' => 80.0], $c);
        $this->assertNull(T::compliance([])['percent']);

        $list = T::checklist($c, true, true, false);
        $this->assertSame([true, true, true, true, false], array_column($list, 'ok'));
        $this->assertSame('Product compliant ≥ 80% · 4 of 5 = 80%', $list[1]['item']);

        $bad = T::checklist(T::compliance([T::COMPLIED, T::NOT_COMPLIED, T::PENDING]), false, false, true);
        $this->assertSame([false, false, false, false, true], array_column($bad, 'ok'));
        $this->assertSame('1 clause not complied', $bad[2]['item']);
        $this->assertSame('Compliance matrix not filled yet', T::checklist(T::compliance([]), true, true, true)[1]['item']);
    }

    public function test_moves_through_the_stages(): void
    {
        $this->assertSame([], T::moveProblems(T::SUBMITTED, $this->t()));
        $this->assertSame([], T::moveProblems(T::SUBMITTED, $this->t(['emd_status' => 'EXEMPT'])));
        $this->assertSame(['bid_due_on', 'clauses', 'emd'], array_keys(T::moveProblems(T::SUBMITTED, $this->t(['bid_due_on' => null, 'clauses' => 0, 'emd_status' => 'NOT_ISSUED']))));
        $this->assertSame(['clauses' => '2 clauses have no answer yet.'], T::moveProblems(T::SUBMITTED, $this->t(['pending_clauses' => 2])));
        $this->assertSame(['clauses' => '1 clause has no answer yet.'], T::moveProblems(T::SUBMITTED, $this->t(['pending_clauses' => 1])));

        $this->assertSame([], T::moveProblems(T::TECHNICAL, $this->t(['stage' => T::SUBMITTED])));
        $this->assertSame([], T::moveProblems(T::FINANCIAL, $this->t(['stage' => T::TECHNICAL])));
        $this->assertSame(['reason' => 'Say why the technical bid was not qualified.'], T::moveProblems(T::LOST, $this->t(['stage' => T::TECHNICAL])));
        $this->assertSame([], T::moveProblems(T::LOST, $this->t(['stage' => T::TECHNICAL, 'reason' => 'Battery backup clause'])));

        $fin = $this->t(['stage' => T::FINANCIAL]);
        $this->assertSame(['result' => 'Record our price and rank from the financial opening.'], T::moveProblems(T::WON, $fin));
        $this->assertSame([], T::moveProblems(T::WON, [...$fin, 'our_rank' => 1, 'our_price' => 4100000.0]));
        $this->assertSame(['result' => 'Only L1 wins: our rank is L2.'], T::moveProblems(T::WON, [...$fin, 'our_rank' => 2, 'our_price' => 4100000.0]));
        $this->assertSame([], T::moveProblems(T::LOST, [...$fin, 'our_rank' => 2, 'our_price' => 4100000.0]));

        // no skipping, no going back
        $this->assertArrayHasKey('stage', T::moveProblems(T::WON, $this->t()));
        $this->assertArrayHasKey('stage', T::moveProblems(T::SUBMITTED, $this->t(['stage' => T::CAPTURED])));
        $this->assertArrayHasKey('stage', T::moveProblems(T::GO, $this->t(['stage' => T::SUBMITTED])));
        // cancelled by the buyer: any open stage, with a reason
        $this->assertSame([], T::moveProblems(T::CANCELLED, $this->t(['stage' => T::CAPTURED, 'reason' => 'Retendered'])));
        $this->assertSame(['reason' => 'Say why the buyer cancelled it.'], T::moveProblems(T::CANCELLED, $this->t()));
        $this->assertArrayHasKey('stage', T::moveProblems(T::CANCELLED, $this->t(['stage' => T::WON, 'reason' => 'x'])));
    }

    public function test_emd(): void
    {
        $this->assertNull(T::emdMoveProblem('NOT_ISSUED', 'SUBMITTED'));
        $this->assertNull(T::emdMoveProblem('NOT_ISSUED', 'EXEMPT'));
        $this->assertNull(T::emdMoveProblem('SUBMITTED', 'REFUNDED'));
        $this->assertNull(T::emdMoveProblem('SUBMITTED', 'FORFEITED'));
        $this->assertNull(T::emdMoveProblem('EXEMPT', 'NOT_ISSUED'));
        $this->assertSame('The EMD cannot go from refunded to submitted.', T::emdMoveProblem('REFUNDED', 'SUBMITTED'));
        $this->assertNotNull(T::emdMoveProblem('NOT_ISSUED', 'REFUNDED'));
    }

    public function test_reminders_before_each_key_date_once(): void
    {
        $dates = ['published_on' => '2026-11-20', 'pre_bid_on' => '2026-12-04', 'query_close_on' => '2026-12-02', 'bid_due_on' => '2026-12-06', 'technical_opening_on' => '2026-12-30', 'financial_opening_on' => null];
        $due = T::remindersDue($dates, '2026-12-03', [3, 1, 0], []);
        $this->assertSame([['key' => 'pre_bid_on:2026-12-04:1', 'field' => 'pre_bid_on', 'days' => 1], ['key' => 'bid_due_on:2026-12-06:3', 'field' => 'bid_due_on', 'days' => 3]], $due);
        // sent ones are not sent again; the next lead time comes later
        $this->assertSame([], T::remindersDue($dates, '2026-12-03', [3, 1, 0], ['pre_bid_on:2026-12-04:1', 'bid_due_on:2026-12-06:3']));
        $this->assertSame(['bid_due_on:2026-12-06:1'], array_column(T::remindersDue($dates, '2026-12-05', [3, 1, 0], ['bid_due_on:2026-12-06:3']), 'key'));
        $this->assertSame('bid_due_on:2026-12-06:0', T::remindersDue(['bid_due_on' => '2026-12-06'], '2026-12-06', [3, 1, 0], [])[0]['key']);
        // a corrigendum moves the date: reminded again
        $this->assertCount(1, T::remindersDue(['bid_due_on' => '2026-12-09'], '2026-12-06', [3, 1, 0], ['bid_due_on:2026-12-06:3']));
        // published is not reminded; past dates are not
        $this->assertSame([], T::remindersDue(['published_on' => '2026-12-04', 'bid_due_on' => '2026-12-01'], '2026-12-03', [3, 1, 0], []));
    }

    public function test_win_rate(): void
    {
        $r = T::winRate([['stage' => T::WON, 'value' => 40.0], ['stage' => T::LOST, 'value' => 60.0], ['stage' => T::LOST, 'value' => 20.0],
            ['stage' => T::NO_GO, 'value' => 9.0], ['stage' => T::GO, 'value' => 5.0], ['stage' => T::CANCELLED, 'value' => 3.0]]);
        $this->assertSame(['decided' => 3, 'won' => 1, 'lost' => 2, 'noGo' => 1, 'open' => 1, 'rate' => 33.3, 'valueRate' => 33.3, 'wonValue' => 40.0], $r);
        $this->assertNull(T::winRate([])['rate']);
    }

    public function test_labels(): void
    {
        $this->assertSame('Go / no-go with approver', T::label(T::GO_PENDING));
        $this->assertSame('Cancelled by buyer', T::label(T::CANCELLED));
        $this->assertTrue(T::isOpen(T::FINANCIAL));
        $this->assertFalse(T::isOpen(T::NO_GO));
    }
}
