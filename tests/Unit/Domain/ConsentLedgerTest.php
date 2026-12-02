<?php

namespace Tests\Unit\Domain;

use App\Domain\Doctors\ConsentLedger;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class ConsentLedgerTest extends TestCase
{
    private function at(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    public function test_no_entry_means_no_consent(): void
    {
        $this->assertSame(
            ['whatsapp' => ['granted' => false, 'since' => null], 'email' => ['granted' => false, 'since' => null]],
            ConsentLedger::current([]),
        );
        $this->assertFalse(ConsentLedger::mayMessage([], 'whatsapp'));
    }

    public function test_each_channel_is_separate(): void
    {
        $entries = [['channel' => 'whatsapp', 'granted' => true, 'recorded_at' => $this->at('2026-03-12')]];

        $this->assertTrue(ConsentLedger::mayMessage($entries, 'whatsapp'));
        $this->assertFalse(ConsentLedger::mayMessage($entries, 'email'));
    }

    public function test_the_latest_entry_decides_whatever_the_order(): void
    {
        $entries = [
            ['channel' => 'whatsapp', 'granted' => false, 'recorded_at' => $this->at('2026-10-01')],
            ['channel' => 'whatsapp', 'granted' => true, 'recorded_at' => $this->at('2026-03-12')],
        ];

        $current = ConsentLedger::current($entries);
        $this->assertFalse($current['whatsapp']['granted'], 'withdrawn in October');
        $this->assertEquals($this->at('2026-10-01'), $current['whatsapp']['since']);

        $entries[] = ['channel' => 'whatsapp', 'granted' => true, 'recorded_at' => $this->at('2026-11-02')];
        $this->assertTrue(ConsentLedger::mayMessage($entries, 'whatsapp'), 'given again in November');
    }

    public function test_two_entries_at_the_same_moment_go_by_record_order(): void
    {
        $same = $this->at('2026-11-02 10:00:00');
        $entries = [
            ['id' => 8, 'channel' => 'email', 'granted' => false, 'recorded_at' => $same],
            ['id' => 7, 'channel' => 'email', 'granted' => true, 'recorded_at' => $same],
        ];

        $this->assertFalse(ConsentLedger::mayMessage($entries, 'email'));
    }

    public function test_unknown_channels_are_never_allowed(): void
    {
        $this->assertFalse(ConsentLedger::mayMessage([['channel' => 'sms', 'granted' => true, 'recorded_at' => $this->at('2026-01-01')]], 'sms'));
    }
}
