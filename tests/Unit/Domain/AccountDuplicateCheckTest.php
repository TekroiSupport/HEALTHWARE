<?php

namespace Tests\Unit\Domain;

use App\Domain\Accounts\DuplicateCheck;
use PHPUnit\Framework\TestCase;

class AccountDuplicateCheckTest extends TestCase
{
    private const EXISTING = [
        ['id' => 1, 'name' => 'Sunrise Multispeciality Hospital', 'city' => 'Hyderabad', 'gstin' => '36AABCS1429B1ZB', 'phones' => ['040-23456789']],
        ['id' => 2, 'name' => 'Sunrise Hospital', 'city' => 'Chennai', 'gstin' => null, 'phones' => []],
        ['id' => 3, 'name' => 'Kaveri District Hospital', 'city' => 'Hyderabad', 'gstin' => null, 'phones' => ['9848012345']],
        ['id' => 4, 'name' => 'Lotus Hospitals', 'city' => 'Hyderabad', 'gstin' => null, 'phones' => []],
    ];

    /**
     * @return list<array{id: int|string, reasons: list<string>}>
     */
    private function check(array $new): array
    {
        return DuplicateCheck::matches($new + ['gstin' => null, 'phones' => []], self::EXISTING);
    }

    public function test_noise_words_and_punctuation_are_ignored_in_names(): void
    {
        $this->assertSame('sunrise', DuplicateCheck::name('The Sunrise Multispeciality Hospital Pvt. Ltd.'));
        $this->assertSame('kaveri district', DuplicateCheck::name('KAVERI District Hospital'));
        $this->assertSame('city', DuplicateCheck::name('Hospital, City'));
        $this->assertSame('the hospital', DuplicateCheck::name('The Hospital'), 'only filler words: keep them all');
    }

    public function test_same_name_in_the_same_city(): void
    {
        $this->assertSame(
            [['id' => 1, 'reasons' => ['Same name in the same city']]],
            $this->check(['name' => 'Sunrise Hospital Pvt Ltd', 'city' => ' hyderabad ']),
        );
    }

    public function test_same_name_in_another_city_is_not_a_duplicate(): void
    {
        $this->assertSame([], $this->check(['name' => 'Sunrise Hospital', 'city' => 'Pune']));
    }

    public function test_a_small_spelling_difference_is_similar(): void
    {
        $this->assertSame(
            [['id' => 3, 'reasons' => ['Similar name in the same city']]],
            $this->check(['name' => 'Kavery District Hospital', 'city' => 'Hyderabad']),
        );
    }

    public function test_different_names_in_one_city_do_not_match(): void
    {
        $this->assertSame([], $this->check(['name' => 'Yashoda Hospitals', 'city' => 'Hyderabad']));
    }

    public function test_gstin_matches_in_any_city_and_case(): void
    {
        $this->assertSame(
            [['id' => 1, 'reasons' => ['Same GSTIN']]],
            $this->check(['name' => 'SMH Pvt Ltd', 'city' => 'Secunderabad', 'gstin' => '36aabcs1429b1zb']),
        );
    }

    public function test_phone_matches_whatever_the_format(): void
    {
        $this->assertSame([1], array_column($this->check(['name' => 'X', 'city' => 'Y', 'phones' => ['+91 40 2345 6789']]), 'id'));
        $this->assertSame([3], array_column($this->check(['name' => 'X', 'city' => 'Y', 'phones' => [null, '098480 12345']]), 'id'));
    }

    public function test_more_reasons_rank_first(): void
    {
        $result = $this->check(['name' => 'Lotus Hospital', 'city' => 'Hyderabad', 'phones' => ['040 23456789']]);

        $this->assertSame([1, 4], array_column($result, 'id'), 'one reason each: existing order kept');

        $result = $this->check(['name' => 'Sunrise', 'city' => 'Hyderabad', 'gstin' => '36AABCS1429B1ZB', 'phones' => ['9848012345']]);
        $this->assertSame(1, $result[0]['id']);
        $this->assertSame(['Same GSTIN', 'Same name in the same city'], $result[0]['reasons']);
        $this->assertSame(3, $result[1]['id']);
    }

    public function test_invalid_gstin_is_ignored(): void
    {
        $this->assertNull(DuplicateCheck::gstin('36AABCS'));
        $this->assertSame('36AABCS1429B1ZB', DuplicateCheck::gstin(' 36aabcs1429b1zb '));
    }
}
