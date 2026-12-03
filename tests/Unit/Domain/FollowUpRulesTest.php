<?php

namespace Tests\Unit\Domain;

use App\Domain\FollowUps\FollowUpRules;
use PHPUnit\Framework\TestCase;

class FollowUpRulesTest extends TestCase
{
    private const DAYS = ['lead' => 7, 'early' => 14, 'late' => 5];

    public function test_idle_limit_by_record_and_stage(): void
    {
        $this->assertSame(7, FollowUpRules::idleLimit('lead', 'ASSIGNED', self::DAYS));
        $this->assertSame(7, FollowUpRules::idleLimit('lead', 'COLD_CALL', self::DAYS));
        $this->assertNull(FollowUpRules::idleLimit('lead', 'CONVERTED', self::DAYS));
        $this->assertNull(FollowUpRules::idleLimit('lead', 'CLOSED', self::DAYS));
        foreach (['A', 'B', 'C1', 'C2'] as $s) {
            $this->assertSame(14, FollowUpRules::idleLimit('opportunity', $s, self::DAYS));
        }
        foreach (['C', 'D', 'C3', 'C4'] as $s) {
            $this->assertSame(5, FollowUpRules::idleLimit('opportunity', $s, self::DAYS));
        }
        foreach (['E', 'F', 'C5'] as $s) {
            $this->assertNull(FollowUpRules::idleLimit('opportunity', $s, self::DAYS));
        }
    }

    public function test_due(): void
    {
        $this->assertTrue(FollowUpRules::due(7, 7, false, false));
        $this->assertFalse(FollowUpRules::due(7, 6, false, false));
        $this->assertFalse(FollowUpRules::due(7, 30, true, false));    // something planned ahead
        $this->assertFalse(FollowUpRules::due(7, 30, false, true));    // a draft already waits
        $this->assertFalse(FollowUpRules::due(null, 30, false, false)); // not followed up
    }

    public function test_kind(): void
    {
        $this->assertSame('whatsapp', FollowUpRules::kind(true, true, false, 'A'));
        $this->assertSame('email', FollowUpRules::kind(false, true, true, 'D'));
        $this->assertSame('meeting', FollowUpRules::kind(false, false, true, 'C'));
        $this->assertSame('meeting', FollowUpRules::kind(false, false, false, 'D'));
        $this->assertSame('meeting', FollowUpRules::kind(false, false, false, 'C4'));
        $this->assertSame('call', FollowUpRules::kind(false, false, false, 'ASSIGNED'));
    }

    public function test_facts_drop_empties_and_trim(): void
    {
        $f = FollowUpRules::facts([
            'kind' => 'whatsapp', 'owner' => 'Anand', 'contact' => 'Dr. Kavitha', 'hospital' => 'Sunrise', 'city' => '', 'record' => 'Opportunity: Tower',
            'stage' => 'Negotiation', 'product' => "BK\n Medical", 'requirement' => null, 'expectedClose' => '31 Mar 2027', 'quote' => 'QT-1 v2 issued',
            'daysQuiet' => 9, 'lastInteraction' => null, 'pendingAction' => 'Call', 'previous' => ['a', 'b', 'c', 'd'],
        ]);
        $this->assertSame('WhatsApp message', $f['Follow-up type']);
        $this->assertSame('BK Medical', $f['Product interest']);
        $this->assertSame('a | b | c', $f['Previous messages']);
        $this->assertSame('9', $f['Days without contact']);
        $this->assertArrayNotHasKey('City', $f);
        $this->assertArrayNotHasKey('Requirement', $f);
        $this->assertArrayNotHasKey('Last interaction', $f);
        $this->assertSame(400, mb_strlen(FollowUpRules::facts([...$this->min(), 'requirement' => str_repeat('x', 900)])['Requirement']));
    }

    public function test_standard_drafts(): void
    {
        $facts = ['Customer' => 'Dr. Kavitha', 'Latest quotation' => 'QT-1 v2 issued', 'Written by' => 'Anand', 'Last interaction' => '3 Dec: demo', 'Pending action' => 'Visit'];
        $this->assertSame('Follow-up: Quotation QT-1 v2', FollowUpRules::standardDraft('whatsapp', $facts)['subject']);
        $this->assertSame('Following up: Your interest in BK Medical', FollowUpRules::standardDraft('email', ['Product interest' => 'BK Medical'])['subject']);
        $this->assertStringContainsString('Regards, Anand, Healthware', FollowUpRules::standardDraft('whatsapp', $facts)['message']);
        $this->assertStringStartsWith("Dear Dr. Kavitha,\n\n", FollowUpRules::standardDraft('email', $facts)['message']);
        $this->assertSame('Ask Dr. Kavitha for a meeting about quotation QT-1 v2. Pending: Visit.', FollowUpRules::standardDraft('meeting', $facts)['message']);
        $this->assertSame('Meeting with Dr. Kavitha', FollowUpRules::standardDraft('meeting', $facts)['subject']);
        $this->assertSame('Call Dr. Kavitha about quotation QT-1 v2. Last time: 3 Dec: demo.', FollowUpRules::standardDraft('call', $facts)['message']);
        $this->assertSame(['subject' => 'Call Sir / Madam', 'message' => 'Call Sir / Madam about our discussion.'], FollowUpRules::standardDraft('call', []));
        $this->assertSame('Ask Sir / Madam for a meeting about our discussion.', FollowUpRules::standardDraft('meeting', ['Record' => 'Lead'])['message']);
    }

    public function test_clean_ai_draft(): void
    {
        $this->assertSame(['subject' => 'Hello there', 'message' => "Line 1\nLine 2"], FollowUpRules::cleanAiDraft("  Hello\n there ", "Line 1\r\nLine 2 ", 'email'));
        $this->assertSame('Follow-up', FollowUpRules::cleanAiDraft('', 'Hi', 'whatsapp')['subject']);
        $this->assertNull(FollowUpRules::cleanAiDraft('S', '  ', 'email'));
        $this->assertNull(FollowUpRules::cleanAiDraft('S', null, 'email'));
        $this->assertNull(FollowUpRules::cleanAiDraft(['S'], 'Hi', 'email'));
        $this->assertNull(FollowUpRules::cleanAiDraft('S', str_repeat('x', 701), 'whatsapp'));
        $this->assertNotNull(FollowUpRules::cleanAiDraft('S', str_repeat('x', 701), 'email'));
    }

    public function test_action_problems(): void
    {
        $base = ['status' => 'pending', 'kind' => 'whatsapp', 'message' => 'Hi', 'when' => '2026-12-20', 'today' => '2026-12-15', 'isOwner' => true];
        $this->assertSame([], FollowUpRules::actionProblems('send', $base));
        $this->assertSame(['draft' => 'Only the person it was drafted for can act on it.'], FollowUpRules::actionProblems('send', [...$base, 'isOwner' => false]));
        $this->assertSame(['draft' => 'This draft has been dealt with already.'], FollowUpRules::actionProblems('send', [...$base, 'status' => 'sent']));
        $this->assertSame(['message' => 'Write the message.', 'when' => 'Choose the day of the next follow-up.'], FollowUpRules::actionProblems('send', [...$base, 'message' => ' ', 'when' => '']));
        $this->assertSame(['when' => 'Choose a day after today.'], FollowUpRules::actionProblems('send', [...$base, 'when' => '2026-12-15']));
        $this->assertSame(['when' => 'Choose a day after today.'], FollowUpRules::actionProblems('send', [...$base, 'when' => '2026-12-14']));
        // a call may be today, not before
        $this->assertSame([], FollowUpRules::actionProblems('send', [...$base, 'kind' => 'call', 'when' => '2026-12-15']));
        $this->assertSame(['when' => 'Choose the day.'], FollowUpRules::actionProblems('send', [...$base, 'kind' => 'meeting', 'when' => '']));
        $this->assertSame(['when' => 'Choose a day after today.'], FollowUpRules::actionProblems('send', [...$base, 'kind' => 'call', 'when' => '2026-12-14']));
        $this->assertSame(['dismiss_reason' => 'Say why it is not needed.'], FollowUpRules::actionProblems('dismiss', [...$base, 'dismissReason' => ' ']));
        $this->assertSame([], FollowUpRules::actionProblems('dismiss', [...$base, 'dismissReason' => 'Spoke yesterday']));
    }

    public function test_escalate(): void
    {
        $this->assertTrue(FollowUpRules::escalate('pending', 2, 2, false));
        $this->assertFalse(FollowUpRules::escalate('pending', 1, 2, false));
        $this->assertFalse(FollowUpRules::escalate('pending', 5, 2, true));
        $this->assertFalse(FollowUpRules::escalate('sent', 5, 2, false));
    }

    /**
     * @return array<string, mixed>
     */
    private function min(): array
    {
        return ['kind' => 'call', 'owner' => 'A', 'record' => 'Lead', 'stage' => 'New', 'daysQuiet' => 1];
    }
}
