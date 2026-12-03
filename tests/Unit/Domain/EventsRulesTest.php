<?php

namespace Tests\Unit\Domain;

use App\Domain\Events\BulkLeadRow as R;
use App\Domain\Events\EventReport;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadTransfer as T;
use PHPUnit\Framework\TestCase;

class EventsRulesTest extends TestCase
{
    private const LISTS = [
        'specialty' => ['UROLOGY' => 'Urology', 'NEPHROLOGY' => 'Nephrology'],
        'product' => ['BK_ULTRASOUND' => 'BK ultrasound', 'RW_LOGIC_4K' => 'ENDOCAM Logic 4K'],
    ];

    public function test_the_header_needs_the_required_columns(): void
    {
        $this->assertSame([], R::headerProblems(['Contact_Name', 'mobile', 'email', 'city', 'product_interest']));
        $this->assertSame([], R::headerProblems(R::COLUMNS));
        $this->assertSame(['Missing columns: city, email.'], R::headerProblems(['contact_name', 'mobile', 'product_interest']));
        $this->assertStringStartsWith('Unknown columns: phone.', R::headerProblems([...R::COLUMNS, 'phone'])[0]);
    }

    public function test_a_good_row_takes_codes_or_labels(): void
    {
        $r = R::check(['contact_name' => ' Dr. Ramesh Kumar ', 'mobile' => '98480 12345', 'email' => 'Ramesh@Lotus.example', 'specialty' => 'urology',
            'hospital_name' => 'Lotus Hospitals', 'city' => 'Hyderabad', 'pin' => '500 034', 'product_interest' => 'BK ultrasound', 'remarks' => ''], self::LISTS);

        $this->assertSame([], $r['problems']);
        $this->assertSame(['Dr. Ramesh Kumar', '+919848012345', 'ramesh@lotus.example', 'UROLOGY', '500034', 'BK_ULTRASOUND', null],
            [$r['data']['contact_name'], $r['data']['mobile'], $r['data']['email'], $r['data']['specialty'], $r['data']['pin'], $r['data']['product_interest'], $r['data']['remarks']]);
        $this->assertSame('RW_LOGIC_4K', R::check(['contact_name' => 'X', 'email' => 'x@y.in', 'city' => 'Pune', 'product_interest' => 'rw_logic_4k'], self::LISTS)['data']['product_interest']);
    }

    public function test_every_problem_of_a_row_is_listed(): void
    {
        $this->assertSame([
            'Name is missing.', 'Give a mobile number or an email.', 'City is missing.', 'Product interest is missing.',
        ], R::check([], self::LISTS)['problems']);

        $this->assertSame([
            'Mobile is not an Indian mobile number.', 'Email is not valid.', 'PIN code is not six digits.',
            'Unknown product interest "Lithotripter".', 'Unknown specialty "Cardiology".',
        ], R::check(['contact_name' => 'X', 'mobile' => '12345', 'email' => 'not-mail', 'city' => 'Pune', 'pin' => '0411', 'product_interest' => 'Lithotripter', 'specialty' => 'Cardiology'], self::LISTS)['problems']);
        $this->assertNull(R::check([], self::LISTS)['data']);
    }

    public function test_cost_per_lead_and_order(): void
    {
        $this->assertSame(['perLead' => 2500.0, 'perOrder' => 50000.0], EventReport::costs(100000.0, 40, 2));
        $this->assertSame(['perLead' => 2500.0, 'perOrder' => null], EventReport::costs(100000.0, 40, 0));
        $this->assertSame(['perLead' => null, 'perOrder' => null], EventReport::costs(null, 40, 2));
        $this->assertSame(['perLead' => null, 'perOrder' => null], EventReport::costs(0.0, 40, 2));
    }

    public function test_a_transfer_needs_both_regional_managers(): void
    {
        $this->assertNull(T::mayRequest(Role::Rm, true, false, true, false));
        $this->assertSame('Only the Regional Manager sends a lead to another region.', T::mayRequest(Role::Exec, true, false, true, false));
        $this->assertSame('Only the Regional Manager sends a lead to another region.', T::mayRequest(Role::Nsm, true, false, true, false));
        $this->assertSame('This lead is not in your region.', T::mayRequest(Role::Rm, false, false, true, false));
        $this->assertSame('That is your own region: assign the lead instead.', T::mayRequest(Role::Rm, true, true, true, false));
        $this->assertSame('Reopen the lead first.', T::mayRequest(Role::Rm, true, false, false, false));
        $this->assertSame('A transfer of this lead is already waiting.', T::mayRequest(Role::Rm, true, false, true, true));

        $this->assertNull(T::mayDecide(Role::Rm, true, T::PENDING));
        $this->assertSame('Only the Regional Manager of the receiving region decides.', T::mayDecide(Role::Rm, false, T::PENDING));
        $this->assertSame('Only the Regional Manager of the receiving region decides.', T::mayDecide(Role::Nsm, true, T::PENDING));
        $this->assertSame('This transfer has been decided already.', T::mayDecide(Role::Rm, true, T::APPROVED));
    }
}
