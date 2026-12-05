<?php

namespace Tests\Unit\Domain;

use App\Domain\Ask\AskIntents;
use PHPUnit\Framework\TestCase;

class AskIntentsTest extends TestCase
{
    public function test_matching(): void
    {
        $cases = [
            'what should I follow up today' => 'follow_ups', 'Overdue calls?' => 'follow_ups', 'my tasks' => 'follow_ups', 'follow-ups' => 'follow_ups',
            'AR outstanding' => 'ar', 'overdue invoices' => 'ar', 'who has not paid, ageing please' => 'ar', 'collections' => 'ar',
            'which lines are below MSP' => 'below_msp', 'below minimum price' => 'below_msp',
            'demos without follow-up' => 'demos', 'Demo status' => 'demos',
            'what is waiting for my approval' => 'approvals', 'week plans to approve' => 'approvals',
            'revenue this month' => 'revenue', 'achievement' => 'revenue',
            'which quotations expire soon' => 'quotes', 'open PIs' => 'quotes', 'quote status' => 'quotes',
            'how is my pipeline' => 'pipeline', 'opportunities closing this month' => 'pipeline',
        ];
        foreach ($cases as $q => $intent) {
            $this->assertSame($intent, AskIntents::match($q), $q);
        }
        $this->assertNull(AskIntents::match('what is the weather'));
        $this->assertNull(AskIntents::match('   '));
        $this->assertNull(AskIntents::match('carpet'));       // "ar" only as a word
    }

    public function test_valid_and_help(): void
    {
        $this->assertTrue(AskIntents::valid('ar'));
        $this->assertFalse(AskIntents::valid('weather'));
        $this->assertFalse(AskIntents::valid(null));
        $h = AskIntents::help();
        $this->assertSame('What I can answer', $h['title']);
        $this->assertCount(count(AskIntents::ALL), $h['examples']);
    }

    public function test_answer_and_money(): void
    {
        $a = AskIntents::answer('T', ['a', 'b', 'c'], 'Open', '/x', 'Nothing.', 2);
        $this->assertSame([['a', 'b'], 1, ['label' => 'Open', 'href' => '/x']], [$a['lines'], $a['more'], $a['link']]);
        $this->assertSame(['Nothing.'], AskIntents::answer('T', [], null, null, 'Nothing.')['lines']);
        $this->assertNull(AskIntents::answer('T', [], null, null, 'x')['link']);
        $this->assertSame('₹46.75 L', AskIntents::money(4675000));
        $this->assertSame('₹1.2 Cr', AskIntents::money(12000000));
        $this->assertSame('₹9,500', AskIntents::money(9500));
        $this->assertSame('−₹1 L', AskIntents::money(-100000));
    }
}
