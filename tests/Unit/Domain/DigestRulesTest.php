<?php

namespace Tests\Unit\Domain;

use App\Domain\Digest\DigestRules;
use PHPUnit\Framework\TestCase;

class DigestRulesTest extends TestCase
{
    private const NONE = [
        'today' => 0, 'firstToday' => [], 'overdue' => 0, 'followUps' => 0, 'quotesToApprove' => 0, 'plansToReview' => 0,
        'doneYesterday' => 0, 'leadsYesterday' => 0, 'quotesDecidedYesterday' => 0, 'teamOverdue' => null,
    ];

    public function test_everything(): void
    {
        $d = DigestRules::compose('Tue 15 Dec', [
            'today' => 5, 'firstToday' => ['10:00 Call: Dr. Rao', '12:00 Site visit: Sunrise', '15:00 Demo: bk5000'], 'overdue' => 2, 'followUps' => 1,
            'quotesToApprove' => 3, 'plansToReview' => 1, 'doneYesterday' => 4, 'leadsYesterday' => 1, 'quotesDecidedYesterday' => 2, 'teamOverdue' => 7,
        ]);
        $this->assertSame('Your day · Tue 15 Dec', $d['title']);
        $this->assertSame([
            'Today: 5 activities — 10:00 Call: Dr. Rao; 12:00 Site visit: Sunrise; 15:00 Demo: bk5000; and 2 more',
            'Overdue: 2 activities to complete or reschedule',
            'Waiting for you: 3 quotations to approve, 1 week plan to review, 1 follow-up draft to review',
            'Your team: 7 activities overdue',
            'Yesterday: 4 activities done, 1 new lead assigned to you, 2 quotations decided',
        ], $d['lines']);
    }

    public function test_singulars_and_partial(): void
    {
        $d = DigestRules::compose('Tue 15 Dec', [...self::NONE, 'today' => 1, 'firstToday' => ['10:00 Call: Dr. Rao'], 'overdue' => 1, 'quotesToApprove' => 1, 'plansToReview' => 2, 'followUps' => 2, 'doneYesterday' => 1, 'leadsYesterday' => 2, 'quotesDecidedYesterday' => 1]);
        $this->assertSame([
            'Today: 1 activity — 10:00 Call: Dr. Rao',
            'Overdue: 1 activity to complete or reschedule',
            'Waiting for you: 1 quotation to approve, 2 week plans to review, 2 follow-up drafts to review',
            'Yesterday: 1 activity done, 2 new leads assigned to you, 1 quotation decided',
        ], $d['lines']);
        $this->assertSame(['Your team: 1 activity overdue'], DigestRules::compose('x', [...self::NONE, 'teamOverdue' => 1])['lines']);
    }

    public function test_nothing_to_say_sends_nothing(): void
    {
        $this->assertNull(DigestRules::compose('Tue 15 Dec', self::NONE));
        $this->assertNull(DigestRules::compose('Tue 15 Dec', [...self::NONE, 'teamOverdue' => 0]));
        // yesterday alone is not worth a message
        $this->assertNull(DigestRules::compose('Tue 15 Dec', [...self::NONE, 'doneYesterday' => 3]));
    }

    public function test_activity_line(): void
    {
        $this->assertSame('10:00 Call: Dr. Rao', DigestRules::activityLine('10:00', 'Call', ' Dr. Rao '));
        $this->assertSame(60, mb_strlen(substr(DigestRules::activityLine('10:00', 'Call', str_repeat('x', 100)), strlen('10:00 Call: '))));
    }
}
