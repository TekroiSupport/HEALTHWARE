<?php

namespace Tests\Unit\Domain;

use App\Domain\Posting\ParentReference;
use App\Domain\Posting\QueueStatus;
use App\Domain\Posting\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PostingRulesTest extends TestCase
{
    public function test_status_moves(): void
    {
        $allowed = [
            ['pending', 'posting'],
            ['posting', 'posted'], ['posting', 'failed'], ['posting', 'pending'],
            ['failed', 'pending'],
        ];

        foreach (QueueStatus::cases() as $from) {
            foreach (QueueStatus::cases() as $to) {
                $this->assertSame(
                    in_array([$from->value, $to->value], $allowed, true),
                    $from->canMoveTo($to),
                    "{$from->value} → {$to->value}",
                );
            }
        }
    }

    public function test_screens_say_not_yet_posted_for_waiting_jobs(): void
    {
        $this->assertSame('Not yet posted', QueueStatus::Pending->label());
        $this->assertSame('Not yet posted', QueueStatus::Posting->label());
        $this->assertSame('Failed', QueueStatus::Failed->label());
    }

    /**
     * @return array<string, array{int|null, int, bool, int}>
     */
    public static function failures(): array
    {
        return [
            'SAP unreachable, first try' => [null, 1, true, 30],
            'SAP unreachable, second try' => [null, 2, true, 120],
            'SAP unreachable, third try' => [null, 3, false, 0],
            'session expired' => [401, 1, true, 30],
            'timeout' => [408, 1, true, 30],
            'rate limited' => [429, 2, true, 120],
            'server error' => [500, 1, true, 30],
            'gateway error' => [502, 2, true, 120],
            'business error' => [400, 1, false, 0],
            'not found' => [404, 1, false, 0],
            'conflict' => [409, 1, false, 0],
        ];
    }

    #[DataProvider('failures')]
    public function test_retry_decision(?int $status, int $attempts, bool $retry, int $delay): void
    {
        $this->assertSame(['retry' => $retry, 'delaySeconds' => $delay], RetryPolicy::afterFailure($status, $attempts));
    }

    public function test_parent_placeholders_are_filled_anywhere_in_the_payload(): void
    {
        $result = ParentReference::fill([
            'CardCode' => '{{parent.CardCode}}',
            'DocumentLines' => [['BaseEntry' => '{{parent.DocEntry}}', 'Quantity' => 2]],
            'Comments' => 'Quote for {{parent.CardCode}}', // not the whole value: left alone
        ], ['CardCode' => 'L00042', 'DocEntry' => 812]);

        $this->assertSame([], $result['missing']);
        $this->assertSame('L00042', $result['payload']['CardCode']);
        $this->assertSame(812, $result['payload']['DocumentLines'][0]['BaseEntry']);
        $this->assertSame('Quote for {{parent.CardCode}}', $result['payload']['Comments']);
    }

    public function test_unknown_parent_keys_are_reported(): void
    {
        $result = ParentReference::fill(['CardCode' => '{{parent.CardCode}}', 'X' => '{{parent.CardCode}}'], ['DocEntry' => 1]);

        $this->assertSame(['CardCode'], $result['missing']);
        $this->assertSame('{{parent.CardCode}}', $result['payload']['CardCode']);
    }
}
