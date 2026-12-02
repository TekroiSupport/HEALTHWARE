<?php

namespace Tests\Unit\Domain;

use App\Domain\Accounts\IndianState;
use App\Domain\Quotations\GstRateHistory;
use App\Domain\Quotations\GstTaxCode;
use PHPUnit\Framework\TestCase;

class SapAlignmentRulesTest extends TestCase
{
    public function test_states_use_hwpls_sap_codes(): void
    {
        $this->assertTrue(IndianState::exists('TS'));
        $this->assertFalse(IndianState::exists('ND'), 'old second Delhi code, not in use');
        $this->assertFalse(IndianState::exists('DUB'), 'a country in SAP\'s list, not a state');
        $this->assertFalse(IndianState::exists(null));
        $this->assertSame('Karnataka', IndianState::name('KT'));
        $this->assertSame('Andhra Pradesh', IndianState::options()[0]['label']);
        $this->assertCount(32, IndianState::options());
    }

    public function test_typed_state_names_become_codes(): void
    {
        $this->assertSame('TS', IndianState::fromName(' telangana '));
        $this->assertSame('RAJ', IndianState::fromName('Rajasthan'));
        $this->assertSame('OR', IndianState::fromName('Orissa'));
        $this->assertSame('DL', IndianState::fromName('New Delhi'));
        $this->assertSame('KT', IndianState::fromName('kt'));
        $this->assertNull(IndianState::fromName('Hyderabad'));
    }

    public function test_a_gstin_belongs_to_one_state(): void
    {
        $this->assertTrue(IndianState::gstinMatches('36AABCS1234F1Z5', 'TS'));
        $this->assertFalse(IndianState::gstinMatches('36AABCS1234F1Z5', 'KT'));
        $this->assertFalse(IndianState::gstinMatches('36AABCS1234F1Z5', null));
        $this->assertSame('CT', IndianState::fromGstin('22AABCJ2967K1ZH'));   // ILS Hospital - Raipur in SAP
        $this->assertSame('WB', IndianState::fromGstin('19AABCJ2967K2Z3'));
        $this->assertNull(IndianState::fromGstin('99AABCJ2967K2Z3'));
        $this->assertNull(IndianState::fromGstin(null));
    }

    public function test_tax_code_by_state_and_rate(): void
    {
        $this->assertSame('CSGST5', GstTaxCode::for(5, 'TS', 'TS'));
        $this->assertSame('CSGST18', GstTaxCode::for(18, 'TS', 'TS'));
        $this->assertSame('IGST5', GstTaxCode::for(5, 'MH', 'TS'));
        $this->assertSame('IGST18', GstTaxCode::for(18, 'KT', 'TS'));
        $this->assertSame('IGST0', GstTaxCode::for(0, 'KT', 'TS'));
        $this->assertNull(GstTaxCode::for(12, 'KT', 'TS'), 'a rate HWPL does not use');
        $this->assertNull(GstTaxCode::for(null, 'KT', 'TS'));
        $this->assertNull(GstTaxCode::for(5, null, 'TS'));
        $this->assertNull(GstTaxCode::for(5, '', 'TS'));
    }

    public function test_rate_from_history(): void
    {
        $r = GstRateHistory::pick([
            ['item' => 'AW00015', 'rate' => 18, 'n' => 854], ['item' => 'AW00015', 'rate' => 0, 'n' => 98],   // 0% ignored
            ['item' => 'BOM0089', 'rate' => 5, 'n' => 16], ['item' => 'BOM0089', 'rate' => 18, 'n' => 5], ['item' => 'BOM0089', 'rate' => 0, 'n' => 7],
            ['item' => 'EXPORT1', 'rate' => 0, 'n' => 3],                                                     // only ever 0%
            ['item' => 'CLEAR', 'rate' => 5, 'n' => 100], ['item' => 'CLEAR', 'rate' => 18, 'n' => 2],
            ['item' => '', 'rate' => 18, 'n' => 311],                                                          // lines with no item
            ['item' => 'ODD', 'rate' => 12, 'n' => 4],
        ]);

        $this->assertSame(['AW00015' => 18, 'BOM0089' => 5, 'CLEAR' => 5, 'EXPORT1' => 0], $r['rates']);
        $this->assertSame(['BOM0089'], array_keys($r['review']), '5 of 21 taxed lines at the other rate: more than a fifth');
    }
}
