<?php

namespace Tests\Unit\Domain;

use App\Domain\Lookups\LookupList;
use App\Domain\Territory\ClusterResolver;
use App\Domain\Territory\TerritoryImport;
use PHPUnit\Framework\TestCase;

class TerritoryTest extends TestCase
{
    private function resolver(): ClusterResolver
    {
        return new ClusterResolver(['500034' => 7, '411001' => 9], ['hyderabad' => 7, 'navi mumbai' => 8]);
    }

    public function test_pin_wins_over_city(): void
    {
        $this->assertSame(['cluster' => 9, 'matchedOn' => 'pin'], $this->resolver()->resolve('411 001', 'Hyderabad'));
    }

    public function test_city_is_used_when_the_pin_is_unknown_or_missing(): void
    {
        $this->assertSame(['cluster' => 7, 'matchedOn' => 'city'], $this->resolver()->resolve('999999', ' HYDERABAD '));
        $this->assertSame(['cluster' => 8, 'matchedOn' => 'city'], $this->resolver()->resolve(null, 'Navi  Mumbai.'));
    }

    public function test_unresolved_goes_to_sales_ops(): void
    {
        $this->assertSame(['cluster' => null, 'matchedOn' => null], $this->resolver()->resolve('560001', 'Bengaluru'));
        $this->assertSame(['cluster' => null, 'matchedOn' => null], $this->resolver()->resolve(null, null));
    }

    public function test_pin_rules(): void
    {
        $this->assertSame('500034', ClusterResolver::normalisePin(' 500 034 '));
        $this->assertNull(ClusterResolver::normalisePin('050034'));
        $this->assertNull(ClusterResolver::normalisePin('50003'));
        $this->assertNull(ClusterResolver::normalisePin('5000345'));
        $this->assertNull(ClusterResolver::normalisePin('50003A'));
        $this->assertNull(ClusterResolver::normalisePin(null));
    }

    public function test_a_good_file_groups_regions_clusters_pins_and_cities(): void
    {
        $r = TerritoryImport::check(['Region', 'Cluster', 'PIN', 'City'], [
            ['South', 'Hyderabad', '500034', 'Hyderabad'],
            ['south', 'Hyderabad', '500003', 'Secunderabad'],
            ['West', 'Pune', '', 'Pune'],
            ['', '', '', ''],
            ['South', 'Chennai', '600001', ''],
        ]);

        $this->assertSame([], $r['errors']);
        $this->assertSame(['South', 'West'], $r['regions']);
        $this->assertSame(['Hyderabad' => 'South', 'Pune' => 'West', 'Chennai' => 'South'], $r['clusters']);
        $this->assertSame(['500034' => 'Hyderabad', '500003' => 'Hyderabad', '600001' => 'Chennai'], $r['pins']);
        $this->assertSame(['hyderabad' => 'Hyderabad', 'secunderabad' => 'Hyderabad', 'pune' => 'Pune'], $r['cities']);
    }

    public function test_wrong_header_is_refused(): void
    {
        $r = TerritoryImport::check(['zone', 'cluster', 'pin', 'city'], [['South', 'Hyderabad', '500034', '']]);
        $this->assertSame(['Line 1: the columns must be region, cluster, pin, city.'], $r['errors']);
    }

    public function test_every_bad_row_is_reported_with_its_line(): void
    {
        $r = TerritoryImport::check(TerritoryImport::HEADER, [
            ['South', 'Hyderabad', '500034', ''],
            ['South', '', '500035', ''],
            ['South', 'Hyderabad', '', ''],
            ['South', 'Hyderabad', '12345', ''],
            ['West', 'Hyderabad', '411001', ''],
            ['South', 'Chennai', '500034', ''],
            ['South', 'Chennai', '', 'hyderabad'],
            ['South', 'Hyderabad', '', 'Hyderabad'],
        ]);

        $this->assertSame([
            'Line 3: region and cluster are both needed.',
            'Line 4: give a PIN code, a city, or both.',
            'Line 5: "12345" is not a six-digit PIN code.',
            'Line 6: cluster Hyderabad is already in region South.',
            'Line 7: PIN 500034 is already mapped to cluster Hyderabad.',
            'Line 9: city Hyderabad is already mapped to cluster Chennai.',
        ], $r['errors']);
        // the refused line 7 left nothing behind: line 8 created Chennai in South
        $this->assertSame(['Hyderabad' => 'South', 'Chennai' => 'South'], $r['clusters']);
    }

    public function test_spec_lists_have_their_values(): void
    {
        $this->assertCount(5, LookupList::AccountClassification->defaults());
        $this->assertSame('Lost to Competitor', LookupList::LossReason->defaults()['COMPETITOR']);
        $this->assertArrayHasKey('OTHER', LookupList::LossReason->defaults());
        $this->assertSame(['MEDBOT', 'DV', 'CMR', 'SSI', 'EDGE', 'KANGDUO'], array_keys(LookupList::RoboticCompetitor->defaults()));
        $this->assertSame(['EXPECTED', 'LIKELY', 'NOT_EXPECTED', 'DEFERRED', 'CANCELLED'], array_keys(LookupList::ForecastStatus->defaults()));
        $this->assertSame([], LookupList::EquipmentStatus->defaults(), 'HWPL has not given equipment statuses yet');
    }

    public function test_other_needs_remarks(): void
    {
        $this->assertTrue(LookupList::remarksRequired('OTHER'));
        $this->assertFalse(LookupList::remarksRequired('BUDGET'));
    }
}
