<?php

namespace Tests\Unit\Domain;

use App\Domain\Steward\RecordMerge;
use PHPUnit\Framework\TestCase;

class RecordMergeTest extends TestCase
{
    public function test_problems(): void
    {
        $a = ['id' => 1, 'company' => 'HWPL', 'sap_card_code' => 'C1'];
        $this->assertNull(RecordMerge::problem('account', $a, ['id' => 2, 'company' => 'HWPL', 'sap_card_code' => null]));
        $this->assertNull(RecordMerge::problem('account', $a, ['id' => 2, 'company' => 'HWPL', 'sap_card_code' => 'C1']));
        $this->assertSame('Choose two different records.', RecordMerge::problem('account', $a, $a));
        $this->assertSame('They belong to different companies.', RecordMerge::problem('doctor', ['id' => 1, 'company' => 'HWPL'], ['id' => 2, 'company' => 'THERACIS']));
        $this->assertStringStartsWith('Both are customers in SAP (C1 and C2)', RecordMerge::problem('account', $a, ['id' => 2, 'company' => 'HWPL', 'sap_card_code' => 'C2']));
        $this->assertNull(RecordMerge::problem('doctor', ['id' => 1, 'company' => 'HWPL'], ['id' => 2, 'company' => 'HWPL']));
    }

    public function test_fill_takes_only_empty_fields_and_joins_remarks(): void
    {
        $kept = ['name' => 'Lotus Hospitals', 'phone' => '040 1', 'gstin' => null, 'beds' => null, 'remarks' => 'Main gate on NH65'];
        $merged = ['name' => 'Lotus Hospital Pvt Ltd', 'phone' => '040 2', 'gstin' => '36AABCL1234F1Z5', 'beds' => 120, 'sap_card_code' => 'C9', 'remarks' => 'Old record'];
        $this->assertSame(['gstin' => '36AABCL1234F1Z5', 'beds' => 120, 'sap_card_code' => 'C9', 'remarks' => "Main gate on NH65\nFrom Lotus Hospital Pvt Ltd: Old record"],
            RecordMerge::fill('account', $kept, $merged));
        $this->assertSame([], RecordMerge::fill('doctor', ['name' => 'A', 'mobile' => '+91 1', 'remarks' => 'same'], ['name' => 'B', 'mobile' => null, 'remarks' => 'same']));
        $this->assertSame(['remarks' => 'From B: x'], RecordMerge::fill('doctor', ['name' => 'A', 'remarks' => null], ['name' => 'B', 'remarks' => 'x']));
    }

    public function test_account_pairs(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'Lotus Hospitals', 'city' => 'Hyderabad', 'gstin' => null, 'phones' => []],
            ['id' => 2, 'name' => 'Lotus Hospital Pvt Ltd', 'city' => 'Hyderabad', 'gstin' => '36AABCL1234F1Z5', 'phones' => ['040 2345 6789']],
            ['id' => 3, 'name' => 'Lotus Hospital', 'city' => 'Pune', 'gstin' => null, 'phones' => ['+91 40 23456789']],
            ['id' => 4, 'name' => 'Ruby', 'city' => 'Pune', 'gstin' => '36AABCL1234F1Z5', 'phones' => []],
        ];
        $pairs = RecordMerge::accountPairs($rows);
        $this->assertSame([
            ['a' => 1, 'b' => 2, 'reasons' => ['Same name in the same city']],
            ['a' => 2, 'b' => 3, 'reasons' => ['Same phone number']],
            ['a' => 2, 'b' => 4, 'reasons' => ['Same GSTIN']],
        ], $pairs);
        $this->assertCount(2, RecordMerge::accountPairs($rows, ['1:2' => true]));
    }

    public function test_doctor_pairs_and_names(): void
    {
        $this->assertSame('k ramesh kumar', RecordMerge::doctorName('Dr. K. Ramesh-Kumar'));
        $rows = [
            ['id' => 1, 'name' => 'Dr. Ramesh Kumar', 'mobile' => '+91 98765 43210', 'email' => null, 'accounts' => [10]],
            ['id' => 2, 'name' => 'Dr. K. Ramesh', 'mobile' => '9876543210', 'email' => null, 'accounts' => [10]],
            ['id' => 3, 'name' => 'Dr. Kavitha Reddy', 'mobile' => null, 'email' => 'K@x.in', 'accounts' => [11]],
            ['id' => 4, 'name' => 'Kavita Reddy', 'mobile' => null, 'email' => 'k@x.in ', 'accounts' => [11]],
            ['id' => 5, 'name' => 'Dr. Kavitha Reddy', 'mobile' => null, 'email' => null, 'accounts' => [12]],   // same name, other hospital: not a match
            ['id' => 6, 'name' => 'Dr. Ramesh Kumar', 'mobile' => null, 'email' => null, 'accounts' => [10]],
        ];
        $pairs = RecordMerge::doctorPairs($rows);
        $this->assertContains(['a' => 1, 'b' => 2, 'reasons' => ['Same mobile', 'Same name at the same hospital']], $pairs);
        $this->assertContains(['a' => 3, 'b' => 4, 'reasons' => ['Same email', 'Similar name at the same hospital']], $pairs);
        $this->assertContains(['a' => 1, 'b' => 6, 'reasons' => ['Same name at the same hospital']], $pairs);
        $this->assertContains(['a' => 2, 'b' => 6, 'reasons' => ['Same name at the same hospital']], $pairs);
        $this->assertSame([], array_filter($pairs, fn ($p) => in_array(5, [$p['a'], $p['b']], true)));
        $this->assertSame(['a' => 1, 'b' => 2], array_slice($pairs[0], 0, 2));   // strongest first
        $this->assertSame([], RecordMerge::doctorPairs([['id' => 1, 'name' => 'Dr. A Rao', 'mobile' => null, 'email' => null, 'accounts' => [1]],
            ['id' => 2, 'name' => 'Dr. B Rao', 'mobile' => null, 'email' => null, 'accounts' => [1]]]));   // initials that do not fit
        $this->assertSame('3:9', RecordMerge::pairKey(9, 3));
    }
}
