<?php

namespace Tests\Unit\Domain;

use App\Domain\Forecast\ForecastMonth as M;
use App\Domain\Forecast\ForecastStatus as S;
use App\Domain\Identity\Role;
use PHPUnit\Framework\TestCase;

class ForecastRulesTest extends TestCase
{
    private const TODAY = '2026-12-03';

    private static function doc(int $id, string $cat, string $status = 'ISSUED', int $version = 1, ?string $valid = null): array
    {
        return ['id' => $id, 'category' => $cat, 'status' => $status, 'version' => $version, 'valid_until' => $valid];
    }

    public function test_the_most_advanced_live_document_sets_the_month(): void
    {
        $bq = self::doc(1, 'BQ', 'ISSUED', 1);
        $dq = self::doc(2, 'DQ', 'ISSUED', 2);
        $pi = self::doc(3, 'PI', 'APPROVED', 3);

        $this->assertSame(['document' => 3, 'category' => 'PI', 'month' => '2026-12'], M::for([$bq, $dq, $pi], self::TODAY), 'PI: this month');
        $this->assertSame(['document' => 2, 'category' => 'DQ', 'month' => '2027-01'], M::for([$bq, $dq], self::TODAY), 'DQ: next month, across the year end');
        $this->assertSame(['document' => 1, 'category' => 'BQ', 'month' => '2027-02'], M::for([$bq], self::TODAY), 'BQ only: the month after next');
        $this->assertNull(M::for([], self::TODAY), 'no document: not in the forecast');
    }

    public function test_only_live_documents_count_and_the_latest_version_wins(): void
    {
        $this->assertNull(M::for([self::doc(1, 'DQ', 'DRAFT'), self::doc(2, 'DQ', 'PENDING'), self::doc(3, 'DQ', 'SUPERSEDED'), self::doc(4, 'DQ', 'REJECTED'), self::doc(5, 'DQ', 'EXPIRED')], self::TODAY));
        $this->assertNull(M::for([self::doc(1, 'PI', 'ISSUED', 1, '2026-12-02')], self::TODAY), 'past its validity');
        $this->assertSame(1, M::for([self::doc(1, 'PI', 'ISSUED', 1, '2026-12-03')], self::TODAY)['document'], 'valid today');

        // an expired PI falls back to the live DQ
        $this->assertSame('DQ', M::for([self::doc(1, 'PI', 'ISSUED', 3, '2026-11-30'), self::doc(2, 'DQ', 'ACCEPTED', 2)], self::TODAY)['category']);
        // the latest DQ version
        $this->assertSame(7, M::for([self::doc(6, 'DQ', 'ISSUED', 1), self::doc(7, 'DQ', 'APPROVED', 2)], self::TODAY)['document']);
        $this->assertSame(9, M::for([self::doc(8, 'DQ', 'ISSUED', 2), self::doc(9, 'DQ', 'ISSUED', 2)], self::TODAY)['document'], 'same version: the later one');
    }

    public function test_month_arithmetic(): void
    {
        $this->assertSame('2027-01', M::add('2026-12', 1));
        $this->assertSame('2027-02', M::add('2026-12', 2));
        $this->assertSame('2026-12', M::add('2026-12', 0));
        $this->assertSame('Jan 2027', M::label('2027-01'));
        // the first of a month is still that month
        $this->assertSame('2027-01', M::for([self::doc(1, 'PI')], '2027-01-01')['month']);
    }

    public function test_commit_and_best_case(): void
    {
        $t = S::totals([
            ['status' => S::EXPECTED, 'value' => 100.0, 'quantity' => 1.0],
            ['status' => S::LIKELY, 'value' => 50.0, 'quantity' => 2.0],
            ['status' => S::NOT_EXPECTED, 'value' => 30.0, 'quantity' => 4.0],
            ['status' => S::DEFERRED, 'value' => 20.0, 'quantity' => 8.0],
            ['status' => S::CANCELLED, 'value' => 10.0, 'quantity' => 16.0],
            ['status' => null, 'value' => 5.0, 'quantity' => 32.0],
        ]);

        $this->assertSame(150.0, $t['commit']);
        $this->assertSame(180.0, $t['bestCase']);
        $this->assertSame(3.0, $t['commitQty']);
        $this->assertSame(7.0, $t['bestCaseQty']);
        $this->assertSame(5.0, $t['none']);
        $this->assertSame(['EXPECTED' => 100.0, 'LIKELY' => 50.0, 'NOT_EXPECTED' => 30.0, 'DEFERRED' => 20.0, 'CANCELLED' => 10.0], $t['byStatus']);
        $this->assertFalse(S::inCommit(null));
        $this->assertFalse(S::inBestCase(S::DEFERRED));
    }

    public function test_who_sets_and_who_overrides(): void
    {
        $this->assertSame('set', S::access(Role::Exec, true, true));
        $this->assertNull(S::access(Role::Exec, false, false), 'another Exec');
        $this->assertSame('override', S::access(Role::Rm, false, true));
        $this->assertNull(S::access(Role::Rm, false, false), 'not their team');
        $this->assertSame('override', S::access(Role::Nsm, false, true));
        $this->assertNull(S::access(Role::Purchase, false, true), 'Purchase reads the forecast, never sets it');
        $this->assertNull(S::access(Role::Admin, true, true));
        $this->assertSame('set', S::access(Role::Rm, true, true), 'an RM who owns the opportunity just sets it');
    }

    public function test_quantity_to_order(): void
    {
        $this->assertSame(3.0, S::toOrder(10.0, 5.0, 2.0));
        $this->assertSame(0.0, S::toOrder(4.0, 5.0, 0.0), 'enough in stock');
        $this->assertSame(12.0, S::toOrder(10.0, -2.0, 0.0), 'stock already short for orders taken: that shortfall is ordered too');
        $this->assertSame(10.0, S::toOrder(10.0, -2.0, 2.0), 'as in SAP: HWPL21608 is 2 short and an open PO for 2 covers it');
        $this->assertSame(0.0, S::toOrder(0.0, 0.0, 0.0));
    }
}
