<?php

namespace Tests\Unit\Domain;

use App\Domain\Universe\DefaultFitRules;
use App\Domain\Universe\FitScore as F;
use PHPUnit\Framework\TestCase;

class FitScoreTest extends TestCase
{
    /** The prototype's BK rule. */
    private function bk(): array
    {
        return DefaultFitRules::for('BK', 'BK')['factors'];
    }

    private function facts(array $o = []): array
    {
        return [...['specialties' => ['HPB'], 'procedures' => ['LIVER_RESECTION' => 14, 'PANCREAS_RESECTION' => 8], 'ots' => 4, 'beds' => 250, 'kol' => true, 'installs' => []], ...$o];
    }

    public function test_the_score_is_the_sum_of_what_is_earned_with_every_reason(): void
    {
        $r = F::score($this->bk(), $this->facts());
        $this->assertSame(100, $r['score']); // resections add up across procedures: 14 + 8 ≥ 20
        $this->assertSame(['Department with BK product fit', 'Liver / pancreas resections ≥ 20 / mo', 'OT count ≥ 3', 'KOL on staff', 'No IOUS installed'], array_column($r['reasons'], 'label'));

        $r = F::score($this->bk(), $this->facts(['procedures' => ['LIVER_RESECTION' => 19], 'kol' => false, 'installs' => [['category' => 'IOUS', 'competitor' => true]]]));
        $this->assertSame(45, $r['score']);
        $this->assertSame([true, false, true, false, false], array_column($r['reasons'], 'earned'));
    }

    public function test_each_factor_on_its_own(): void
    {
        $one = fn (string $kind, array $params, array $facts) => F::score([['kind' => $kind, 'label' => 'x', 'weight' => 10, 'params' => $params]], $this->facts($facts))['score'];
        $this->assertSame(10, $one('DEPARTMENT', ['specialties' => ['UROLOGY', 'HPB']], []));
        $this->assertSame(0, $one('DEPARTMENT', ['specialties' => ['ENT']], []));
        $this->assertSame(0, $one('DEPARTMENT', ['specialties' => ['HPB']], ['specialties' => []]));
        $this->assertSame(10, $one('PROCEDURES', ['procedures' => ['PCNL'], 'min' => 50], ['procedures' => ['PCNL' => 50]]));
        $this->assertSame(0, $one('PROCEDURES', ['procedures' => ['PCNL'], 'min' => 50], ['procedures' => ['PCNL' => 49, 'URS' => 30]]));
        $this->assertSame(10, $one('OTS', ['min' => 3], ['ots' => 3]));
        $this->assertSame(0, $one('OTS', ['min' => 3], ['ots' => null]), 'unknown is not earned');
        $this->assertSame(10, $one('BEDS', ['min' => 300], ['beds' => 300]));
        $this->assertSame(0, $one('BEDS', ['min' => 300], ['beds' => 299]));
        $this->assertSame(0, $one('KOL', [], ['kol' => false]));
        $this->assertSame(10, $one('NO_INSTALL', ['category' => 'IOUS'], ['installs' => [['category' => 'LASER', 'competitor' => true]]]));
        $this->assertSame(0, $one('NO_INSTALL', ['category' => 'IOUS'], ['installs' => [['category' => 'IOUS', 'competitor' => false]]]), 'ours counts as installed');
        $this->assertSame(10, $one('NO_COMPETITOR', ['category' => 'IOUS'], ['installs' => [['category' => 'IOUS', 'competitor' => false]]]), 'ours is not a competitor');
        $this->assertSame(0, $one('NO_COMPETITOR', ['category' => 'IOUS'], ['installs' => [['category' => 'IOUS', 'competitor' => true]]]));
        $this->assertSame(0, $one('UNKNOWN', [], []));
        // never above 100
        $this->assertSame(100, F::score([['kind' => 'KOL', 'label' => 'a', 'weight' => 70], ['kind' => 'KOL', 'label' => 'b', 'weight' => 70]], $this->facts())['score']);
    }

    public function test_bands(): void
    {
        $this->assertSame(F::PROSPECT, F::band(60, 60, 40));
        $this->assertSame(F::WATCH, F::band(59, 60, 40));
        $this->assertSame(F::WATCH, F::band(40, 60, 40));
        $this->assertSame(F::LOW, F::band(39, 60, 40));
    }

    public function test_what_admin_must_get_right_in_a_rule(): void
    {
        $this->assertSame([], F::ruleProblems($this->bk(), 60, 40));
        $this->assertSame(['Add at least one factor.'], F::ruleProblems([], 60, 40));
        $bad = [
            ['kind' => 'WHATEVER', 'label' => 'x', 'weight' => 10],
            ['kind' => 'KOL', 'label' => ' ', 'weight' => 0],
            ['kind' => 'DEPARTMENT', 'label' => 'x', 'weight' => 10, 'params' => ['specialties' => []]],
            ['kind' => 'PROCEDURES', 'label' => 'x', 'weight' => 10, 'params' => ['procedures' => ['PCNL']]],
            ['kind' => 'PROCEDURES', 'label' => 'x', 'weight' => 10, 'params' => []],
            ['kind' => 'OTS', 'label' => 'x', 'weight' => 10, 'params' => ['min' => 0]],
            ['kind' => 'NO_COMPETITOR', 'label' => 'x', 'weight' => 10, 'params' => []],
        ];
        $this->assertSame([
            'Factor 1: choose what it checks.', 'Factor 2: give it a label.', 'Factor 2: the weight is a whole number from 1 to 100.',
            'Factor 3: choose the specialties.', 'Factor 4: give the monthly minimum.', 'Factor 5: choose the procedures.',
            'Factor 6: give the minimum.', 'Factor 7: choose the equipment.',
        ], F::ruleProblems($bad, 60, 40));
        $heavy = [['kind' => 'KOL', 'label' => 'a', 'weight' => 60], ['kind' => 'KOL', 'label' => 'b', 'weight' => 50]];
        $this->assertSame(['The weights add up to 110; the most is 100.'], F::ruleProblems($heavy, 60, 40));
        $this->assertSame(['The watch list starts below the prospect mark, and both are from 1 to 100.'], F::ruleProblems($this->bk(), 40, 40));
        $this->assertCount(1, F::ruleProblems($this->bk(), 101, 40));
        $this->assertCount(1, F::ruleProblems($this->bk(), 60, 0));
    }

    public function test_the_suggested_rules_are_valid_and_add_up_to_100(): void
    {
        foreach (array_keys(DefaultFitRules::DEPARTMENTS) as $code) {
            $r = DefaultFitRules::for($code, $code);
            $this->assertSame([], F::ruleProblems($r['factors'], $r['prospect_at'], $r['watch_at']), $code);
            $this->assertSame(100, array_sum(array_column($r['factors'], 'weight')), $code);
        }
        $this->assertNull(DefaultFitRules::for('THERACIS', 'X'));
        // the prototype's BK rule, as it was
        $this->assertSame([30, 25, 15, 15, 15], array_column($this->bk(), 'weight'));
    }
}
