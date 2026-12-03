<?php

namespace Tests\Unit\Domain;

use App\Domain\Admin\SettingsCatalog as S;
use App\Domain\Identity\Role;
use App\Domain\Quotations\DiscountBands as B;
use PHPUnit\Framework\TestCase;

class AdminMastersRulesTest extends TestCase
{
    public function test_discount_bands(): void
    {
        $rw = [['upTo' => 15.0, 'approver' => null], ['upTo' => 30.0, 'approver' => Role::Rm], ['upTo' => null, 'approver' => Role::Support]];
        $this->assertSame([], B::problems($rw));
        $this->assertSame('up to 15% → Sales Exec; up to 30% → Regional Manager; above → Sales Support', B::describe($rw));
        $this->assertSame('up to 12.5% → Sales Support', B::describe([['upTo' => 12.5, 'approver' => Role::Support]]));
        $this->assertSame('no bands: discounted quotations are blocked', B::describe([]));

        $this->assertSame(['Give at least one band.'], B::problems([]));
        $this->assertSame(['Band 1: only the last band may have no upper limit.'], B::problems([['upTo' => null, 'approver' => null], ['upTo' => 30.0, 'approver' => Role::Rm]]));
        $this->assertSame(['Band 2: limits go up, each above the one before, up to 100%.'], B::problems([['upTo' => 20.0, 'approver' => null], ['upTo' => 20.0, 'approver' => Role::Rm]]));
        $this->assertSame(['Band 1: limits go up, each above the one before, up to 100%.'], B::problems([['upTo' => 120.0, 'approver' => null]]));
        $this->assertSame(['Band 1: limits go up, each above the one before, up to 100%.'], B::problems([['upTo' => 0.0, 'approver' => null]]));
        $this->assertSame(['Band 1: choose who approves.'], B::problems([['upTo' => 10.0, 'approver' => Role::Dealer]]));
        // the NSM is not a band approver: a discount is never routed to them by band
        $this->assertSame(['Band 1: choose who approves.'], B::problems([['upTo' => null, 'approver' => Role::Nsm]]));
    }

    public function test_settings_are_read_by_their_type_and_range(): void
    {
        $this->assertSame([7.5, null], S::parse('rm_msp_limit_percent', ' 7.5 '));
        $this->assertSame([null, 'From 0 to 100.'], [null, S::parse('rm_msp_limit_percent', '120')[1]]);
        $this->assertSame([null, 'A number.'], S::parse('rm_msp_limit_percent', 'five'));
        $this->assertSame([45, null], S::parse('quote_valid_days', '45'));
        $this->assertSame([null, 'A whole number.'], S::parse('quote_valid_days', '4.5'));
        $this->assertSame('From 1 to 365.', S::parse('quote_valid_days', '0')[1]);
        $this->assertSame([12000000.0, null], S::parse('tender_nsm_above', '12000000'));
        $this->assertSame([null, null], S::parse('travel_rate_per_km', ''));
        $this->assertSame([6.5, null], S::parse('travel_rate_per_km', '6.5'));
        $this->assertSame([[7, 2, 0], null], S::parse('tender_reminder_days', '2, 7,0,2'));
        $this->assertSame('Whole numbers separated by commas, e.g. 3,1,0.', S::parse('tender_reminder_days', '3,x')[1]);
        $this->assertSame('From 0 to 60.', S::parse('tender_reminder_days', '90')[1]);
        $this->assertSame('Unknown setting.', S::parse('sap_db_password', 'x')[1]);
        foreach (S::all() as $key => $def) {
            $this->assertArrayHasKey($key, require __DIR__.'/../../../config/crm.php', "{$key} must be a config/crm.php setting");
        }
    }
}
