<?php

namespace Tests\Unit\Domain;

use App\Domain\Accounts\AccountSummary;
use PHPUnit\Framework\TestCase;

class AccountSummaryTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function c(array $over = []): array
    {
        return [
            'name' => 'Sunrise', 'kind' => 'Corporate', 'city' => 'Hyderabad', 'state' => 'Telangana', 'region' => 'South', 'cluster' => 'Hyderabad', 'owner' => 'Anand',
            'beds' => 250, 'ots' => 8, 'departments' => ['Radiology', 'Urology'],
            'doctors' => 3, 'kols' => 1, 'whatsapp' => 2, 'email' => 1, 'primary' => 'Dr. Kavitha, HOD Urology',
            'open' => [['title' => 'Tower', 'stage' => 'Negotiation', 'principal' => 'Richard Wolf', 'closeOn' => 'Jan 2027']], 'won12' => 1, 'lost12' => 0,
            'quote' => ['no' => 'QT-1', 'version' => 3, 'validUntil' => '28 Dec 2026'],
            'lastContact' => ['date' => '2 Dec', 'what' => 'Call: Dr. Rao (Interested)'], 'daysQuiet' => 3, 'next' => ['date' => '10 Dec', 'what' => 'Site visit: Sunrise'], 'overdue' => 1,
            'demo' => ['no' => 'DM-1', 'unit' => 'bk5000', 'dates' => '4 Dec – 7 Dec 2026', 'status' => 'Closed', 'score' => 4.5],
            'tenders' => 1, 'nextBidDue' => '20 Jan 2027', 'sapCode' => 'C07185', ...$over,
        ];
    }

    public function test_facts_and_standard_lines(): void
    {
        $f = AccountSummary::facts($this->c());
        $this->assertSame('Sunrise: Corporate, Hyderabad, Telangana', $f['Account']);
        $this->assertSame('3 (1 KOL); 2 agreed to WhatsApp, 1 to email', $f['Doctors']);
        $this->assertSame([
            'Sunrise: Corporate, Hyderabad, Telangana · 250 beds, 8 OTs.',
            'Territory: South · Hyderabad · owner Anand',
            'Departments: Radiology, Urology',
            'Doctors: 3 (1 KOL); 2 agreed to WhatsApp, 1 to email. Primary contact: Dr. Kavitha, HOD Urology',
            'Open opportunities: Tower (Negotiation, Richard Wolf, closes Jan 2027)',
            'Last 12 months: 1 won, 0 lost',
            'Latest quotation: QT-1 v3 issued, valid until 28 Dec 2026',
            'Last contact: 2 Dec: Call: Dr. Rao (Interested) (3 days ago). Next: 10 Dec: Site visit: Sunrise',
            'Overdue activities: 1',
            'Latest demo: DM-1 bk5000, 4 Dec – 7 Dec 2026, Closed, feedback 4.5 / 5',
            'Open tenders: 1, next bid due 20 Jan 2027',
            'In SAP: customer C07185',
        ], AccountSummary::standard($f));
    }

    public function test_a_bare_account(): void
    {
        $f = AccountSummary::facts($this->c(['state' => null, 'owner' => null, 'beds' => null, 'ots' => null, 'departments' => [], 'doctors' => 0, 'kols' => 0, 'whatsapp' => 0, 'email' => 0,
            'primary' => null, 'open' => [], 'won12' => 0, 'lost12' => 0, 'quote' => null, 'lastContact' => null, 'daysQuiet' => null, 'next' => null, 'overdue' => 0,
            'demo' => null, 'tenders' => 0, 'nextBidDue' => null, 'sapCode' => null]));
        $this->assertSame([
            'Sunrise: Corporate, Hyderabad.',
            'Territory: South · Hyderabad',
            'Doctors: none recorded',
            'Open opportunities: none',
            'Last contact: none recorded. Next: nothing',
            'In SAP: not yet a customer',
        ], AccountSummary::standard($f));
        $many = array_fill(0, 7, ['title' => 'T', 'stage' => 'Prospect', 'principal' => 'BK', 'closeOn' => 'Mar 2027']);
        $this->assertStringEndsWith('; and 2 more', AccountSummary::facts($this->c(['open' => $many]))['Open opportunities']);
    }

    public function test_next_step(): void
    {
        $this->assertSame('Complete or reschedule the overdue activity.', AccountSummary::nextStep(1, true, 1, null, '2026-12-05', 3));
        $this->assertSame('Complete or reschedule the overdue activities.', AccountSummary::nextStep(2, true, 1, null, '2026-12-05', 3));
        $this->assertSame('The quotation is valid until 19 Dec: follow up before then.', AccountSummary::nextStep(0, true, 1, '2026-12-19', '2026-12-05', 3));
        $this->assertSame('Nothing is planned: plan the next call or visit.', AccountSummary::nextStep(0, false, 1, '2026-12-20', '2026-12-05', 3));   // 15 days: not yet
        $this->assertSame('Nothing is planned: plan the next call or visit.', AccountSummary::nextStep(0, false, 1, '2026-12-01', '2026-12-05', 3));   // expired
        $this->assertSame('No open opportunity and no recent contact: worth a prospecting visit.', AccountSummary::nextStep(0, false, 0, null, '2026-12-05', 120));
        $this->assertSame('No open opportunity and no recent contact: worth a prospecting visit.', AccountSummary::nextStep(0, false, 0, null, '2026-12-05', null));
        $this->assertNull(AccountSummary::nextStep(0, false, 0, null, '2026-12-05', 10));
        $this->assertNull(AccountSummary::nextStep(0, true, 2, null, '2026-12-05', 1));
    }

    public function test_clean_ai(): void
    {
        $this->assertSame(['summary' => "A.\nB.", 'nextStep' => 'Call Dr. Rao.'], AccountSummary::cleanAi(" A.\r\nB. ", " Call\n Dr. Rao. "));
        $this->assertSame(['summary' => 'A.', 'nextStep' => null], AccountSummary::cleanAi('A.', ''));
        $this->assertSame(['summary' => 'A.', 'nextStep' => null], AccountSummary::cleanAi('A.', null));
        $this->assertNull(AccountSummary::cleanAi(' ', 'x'));
        $this->assertNull(AccountSummary::cleanAi(null, 'x'));
        $this->assertNull(AccountSummary::cleanAi(str_repeat('x', 1501), 'x'));
    }
}
