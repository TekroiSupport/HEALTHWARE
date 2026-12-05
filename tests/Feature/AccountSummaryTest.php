<?php

namespace Tests\Feature;

use App\Ai\AccountSummarizer;
use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private Account $account;

    /** @var list<array<string, string>> */
    public array $asked = [];

    public ?array $answer = ['summary' => 'Sunrise is a 250-bed corporate hospital. The tower quotation is with Dr. Kavitha.', 'nextStep' => 'Call Dr. Kavitha before 28 Dec.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->exec = User::factory()->role(Role::Exec)->create(['name' => 'Anand']);
        $this->exec->clusters()->attach($hyd);
        $this->account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'state' => 'TS',
            'cluster_id' => $hyd->id, 'owner_id' => $this->exec->id, 'beds' => 250, 'sap_card_code' => 'C07185']);
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha', 'specialty' => 'UROLOGY', 'kol_level' => 'NATIONAL']);
        $this->account->doctors()->attach($doctor->id, ['designation' => 'HOD Urology', 'is_primary' => true]);
        DoctorConsent::create(['doctor_id' => $doctor->id, 'channel' => 'whatsapp', 'granted' => true, 'source' => 'WRITTEN', 'recorded_at' => now()->subMonth()]);
        $opp = Opportunity::forceCreate(['company' => 'HWPL', 'title' => 'Endoscopy tower', 'account_id' => $this->account->id, 'doctor_id' => $doctor->id, 'principal_id' => Principal::where('code', 'RW')->value('id'),
            'stage' => 'D', 'expected_value' => 4675000, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        QuoteVersion::create(['opportunity_id' => $opp->id, 'quote_no' => 'QT-1187', 'version' => 2, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 4675000, 'valid_until' => '2026-12-28']);
        Activity::forceCreate(['company' => 'HWPL', 'type' => 'DEMO', 'subject' => 'Demo at Sunrise', 'starts_at' => '2026-12-06 10:00:00', 'status' => 'COMPLETED', 'completed_at' => '2026-12-06 15:00:00',
            'outcome' => 'INTERESTED', 'next_action' => 'CALL', 'opportunity_id' => $opp->id, 'account_id' => $this->account->id, 'owner_id' => $this->exec->id]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function summary(): ?array
    {
        return $this->as($this->exec)->get("/accounts/{$this->account->id}", ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Accounts/Show',
            'X-Inertia-Partial-Data' => 'summary', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])->assertOk()->json('props.summary');
    }

    private function aiOn(): void
    {
        $test = $this;
        $this->app->instance(AccountSummarizer::class, new class($test) implements AccountSummarizer
        {
            public function __construct(private readonly AccountSummaryTest $t) {}

            public function summarise(array $facts): ?array
            {
                $this->t->asked[] = $facts;

                return $this->t->answer;
            }

            public function isAi(): bool
            {
                return true;
            }
        });
    }

    public function test_without_ai_the_standard_summary_shows_at_once(): void
    {
        $s = $this->summary();
        $this->assertFalse($s['byAi']);
        $this->assertFalse($s['aiAvailable']);
        $this->assertSame('Sunrise: Corporate, Hyderabad, Telangana · 250 beds.', $s['lines'][0]);
        $this->assertContains('Doctors: 1 (1 KOL); 1 agreed to WhatsApp, 0 to email. Primary contact: Dr. Kavitha, HOD Urology', $s['lines']);
        $this->assertContains('Open opportunities: Endoscopy tower (Negotiation, Richard Wolf, closes Jan 2027)', $s['lines']);
        $this->assertContains('Last contact: 6 Dec: Demo: Demo at Sunrise (Interested) (9 days ago). Next: nothing', $s['lines']);
        $this->assertSame('The quotation is valid until 28 Dec: follow up before then.', $s['nextStep']);
        $this->assertDatabaseCount('account_summaries', 0);   // nothing to keep: it is made fresh each time
    }

    public function test_with_ai_it_is_written_when_asked_and_kept_a_day(): void
    {
        $this->aiOn();
        $this->assertNull($this->summary());                 // nothing yet: each one costs a request
        $this->as($this->exec)->post("/accounts/{$this->account->id}/summary")->assertRedirect();
        $s = $this->summary();
        $this->assertSame([['Sunrise is a 250-bed corporate hospital. The tower quotation is with Dr. Kavitha.'], 'Call Dr. Kavitha before 28 Dec.', true, true],
            [$s['lines'], $s['nextStep'], $s['byAi'], $s['aiAvailable']]);
        $this->assertCount(1, $this->asked);
        // the AI sees no amounts
        $this->assertStringNotContainsString('4675000', json_encode($this->asked));
        $this->assertStringNotContainsString('46', json_encode($this->asked[0]['Open opportunities']));

        $this->travel(25)->hours();
        $this->assertNull($this->summary());

        // an unusable answer: the standard summary, kept as such
        $this->answer = ['summary' => '', 'nextStep' => 'x'];
        $this->as($this->exec)->post("/accounts/{$this->account->id}/summary");
        $s = $this->summary();
        $this->assertFalse($s['byAi']);
        $this->assertSame('Sunrise: Corporate, Hyderabad, Telangana · 250 beds.', $s['lines'][0]);
    }

    public function test_only_accounts_the_person_may_see(): void
    {
        $other = User::factory()->role(Role::Exec)->create();
        $this->as($other)->post("/accounts/{$this->account->id}/summary")->assertNotFound();
    }
}
