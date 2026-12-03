<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\OrderRequest;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\ToumaiProgramme;
use App\Models\User;
use App\Sap\SapAccountFinancials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class RoboticTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $rm;

    private User $other;

    private Account $account;

    private SapAccountFinancials $fin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $this->other = User::factory()->role(Role::Exec)->create(['manager_id' => User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id])->id]);
        $this->account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Meridian Hospitals', 'classification' => 'CORPORATE', 'state' => 'TS',
            'address' => 'Road 2', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id, 'sap_card_code' => 'C04411']);

        $this->fin = new class extends SapAccountFinancials
        {
            public float $received = 0.0;

            public bool $down = false;

            public array $asked = [];

            public function advancesSince(string $cardCode, string $since): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }
                $this->asked = [$cardCode, $since];

                return ['total' => $this->received, 'receipts' => $this->received > 0 ? [['docNum' => 820, 'date' => '2026-12-01', 'amount' => $this->received, 'kind' => 'Advance receipt']] : []];
            }
        };
        $this->app->instance(SapAccountFinancials::class, $this->fin);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function create(array $robotic): TestResponse
    {
        return $this->as($this->exec)->post('/opportunities', [
            'title' => 'Toumai system', 'account_id' => $this->account->id, 'contact_name' => 'Dr. Varma', 'principal_id' => Principal::where('code', 'MICROPORT')->value('id') ?? Principal::value('id'),
            'channel' => 'direct', 'expected_value' => 180000000, 'expected_close_on' => '2027-06-30', 'source' => 'WEBSITE',
            'lines' => [['product' => 'BK_ULTRASOUND', 'description' => 'Toumai MT-1000', 'quantity' => 1, 'unit_value' => 180000000]],
            'pipeline' => 'robotic', 'robotic' => $robotic,
        ]);
    }

    private function move(string $to, ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->exec)->post('/opportunities/'.Opportunity::sole()->id.'/move', ['stage' => $to]);
    }

    private function save(array $data, ?User $by = null): TestResponse
    {
        $r = Opportunity::sole()->robotic;

        return $this->as($by ?? $this->exec)->put('/opportunities/'.Opportunity::sole()->id.'/robotic', [
            'country' => $r->country, 'city' => $r->city, 'city_type' => $r->city_type, 'hotspot' => $r->hotspot, 'leader_id' => $r->leader_id, ...$data,
        ]);
    }

    public function test_a_robotic_opportunity_starts_at_c1_with_its_c1_fields(): void
    {
        $this->create(['country' => 'India'])->assertSessionHasErrors(['robotic.city_type' => 'Choose the city type.', 'robotic.hotspot', 'robotic.leader_id']);
        $this->create(['country' => 'India', 'city_type' => 'T1', 'hotspot' => true, 'leader_id' => $this->rm->id])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Opportunity created at stage C1.');
        $o = Opportunity::sole();
        $this->assertSame(['robotic', 'C1', 'Hyderabad', 10], [$o->pipeline, $o->stage->value, $o->robotic->city, $o->robotic->probability]);
        $this->assertSame(18000000.0, $o->weightedValue());

        $this->as($this->exec)->get('/opportunities?pipeline=robotic')->assertInertia(fn (Assert $p) => $p->where('pipeline', 'robotic')
            ->where('columns.0.stage', 'C1')->where('columns.0.count', 1)->where('columns.4.stage', 'C5')->where('totals.weighted', 18000000));
        $this->as($this->exec)->get('/opportunities')->assertInertia(fn (Assert $p) => $p->where('columns.0.stage', 'A')->where('totals.total', 0));
        $this->as($this->exec)->get("/opportunities/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('opportunity.pipeline', 'robotic')
            ->where('robotic.fields.city_type', 'T1')->where('robotic.accountType', 'Corporate')
            ->where('moves.0.stage', 'C2')->where('moves.0.missing', ['Surgeon discussion or presentation logged', 'User, influencer, gatekeeper and decision maker named', 'Competition recorded', 'Risk appetite and financial capability rated']));
    }

    public function test_the_gates_from_c2_to_c5(): void
    {
        $this->create(['country' => 'India', 'city_type' => 'T1', 'hotspot' => false, 'leader_id' => $this->rm->id]);
        $this->move('C3')->assertSessionHasErrors('stage');   // one stage at a time
        $this->move('C2')->assertSessionHasErrors('stage');

        $this->save(['surgeon_discussion_on' => '2026-11-20'])->assertSessionHasErrors(['surgeon_discussion_note' => 'Say what was discussed.']);
        $this->save(['surgeon_discussion_on' => '2026-11-20', 'surgeon_discussion_note' => 'Presented Toumai to the urology team', 'user_name' => 'Dr. Varma', 'influencer' => 'Dr. Rao',
            'gatekeeper' => 'Mr. Shah (purchase)', 'decision_maker' => 'Dr. Menon (CEO)', 'competition' => ['DV', 'SSI'], 'risk_appetite' => 'HIGH', 'financial_capability' => 'MEDIUM'])->assertSessionHasNoErrors();
        $this->move('C2')->assertSessionHasNoErrors();
        $this->assertSame(25, Opportunity::sole()->robotic->fresh()->probability, 'the stage default (D9)');

        // C3: the Exec who owns it confirms
        $this->save(['conviction_on' => '2026-11-28', 'conviction_kind' => 'CASE_VIDEO', 'doi' => 'EARLY_ADOPTER', 'conviction_confirmed' => true], $this->rm)
            ->assertSessionHasErrors(['conviction_confirmed' => 'Only the Sales Exec who owns the opportunity confirms this.']);
        $this->save(['conviction_on' => '2026-11-28', 'conviction_kind' => 'CASE_VIDEO', 'doi' => 'EARLY_ADOPTER'], $this->rm)->assertSessionHasNoErrors();
        $this->move('C3')->assertSessionHasErrors(['stage']);
        $this->save(['conviction_on' => '2026-11-28', 'conviction_kind' => 'CASE_VIDEO', 'doi' => 'EARLY_ADOPTER', 'conviction_confirmed' => true])->assertSessionHasNoErrors();
        $this->move('C3')->assertSessionHasNoErrors();

        // C4: negotiations, an Exec-set probability that later moves keep, a discounted quote
        $this->save(['nego_surgeon_on' => '2026-12-01', 'nego_purchase_on' => '2026-12-02', 'nego_finance_on' => '2026-12-03', 'probability' => 60, 'purchase_month' => '2027-03',
            'conviction_on' => '2026-11-28', 'conviction_kind' => 'CASE_VIDEO', 'doi' => 'EARLY_ADOPTER', 'conviction_confirmed' => true])->assertSessionHasNoErrors();
        $this->move('C4')->assertSessionHasErrors(['stage']);
        QuoteVersion::create(['opportunity_id' => Opportunity::sole()->id, 'quote_no' => 'QT-2001', 'version' => 1, 'category' => 'DQ', 'status' => 'ISSUED', 'total_net' => 180000000]);
        $this->move('C4')->assertSessionHasNoErrors();
        $this->assertSame(60, Opportunity::sole()->robotic->fresh()->probability, 'the Exec\'s own probability stays');

        // C5: the customer PO and the 10% advance in SAP
        $this->move('C5')->assertSessionHasErrors(['stage']);
        $o = Opportunity::sole();
        $pi = QuoteVersion::create(['opportunity_id' => $o->id, 'quote_no' => 'QT-2001', 'version' => 2, 'category' => 'PI', 'status' => 'ACCEPTED', 'total_net' => 180000000, 'issued_at' => '2026-11-30 10:00:00']);
        OrderRequest::create(['opportunity_id' => $o->id, 'quote_version_id' => $pi->id, 'account_id' => $this->account->id, 'po_number' => 'MH/PO/9', 'po_date' => '2026-12-01',
            'po_value' => 180000000, 'deliver_by' => '2027-02-01', 'po_file' => 'x', 'po_file_name' => 'po.pdf', 'status' => 'QUEUED', 'created_by' => $this->exec->id]);
        $this->fin->received = 17999999;
        $this->as($this->exec)->get("/opportunities/{$o->id}")->assertInertia(fn (Assert $p) => $p
            ->where('moves.0.missing', ['10% advance received in SAP (₹17,999,999 so far of ₹18,000,000)'])->has('robotic.advanceReceipts', 1));
        $this->assertSame(['C04411', '2026-11-30'], $this->fin->asked, 'advances since the PI was issued');
        $this->fin->down = true;
        $this->move('C5')->assertSessionHasErrors(['stage' => 'Advance received in SAP (SAP could not be read just now)']);
        $this->fin->down = false;
        $this->fin->received = 18000000;
        $this->move('C5')->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertTrue($o->stage->isWon());
        $this->assertSame(180000000.0, $o->weightedValue());
        $this->assertSame(['R1', $this->exec->id], [ToumaiProgramme::sole()->step, ToumaiProgramme::sole()->owner_id], 'the site\'s Toumai programme opens');
        $this->move('C4')->assertSessionHasErrors('stage');   // only the RM or NSM reopens
    }

    public function test_the_robotic_report_r11(): void
    {
        $this->create(['country' => 'India', 'city_type' => 'T2', 'hotspot' => true, 'leader_id' => $this->rm->id]);
        $this->save(['competition' => ['DV', 'KANGDUO'], 'doi' => 'INNOVATOR', 'user_name' => 'Dr. Varma']);

        $this->as($this->rm)->get('/opportunities/robotic-report')->assertInertia(fn (Assert $p) => $p->component('Opportunities/RoboticReport')
            ->has('rows', 1)->where('rows.0.cityType', 'T2 · Tier 2')->where('rows.0.hotspot', 'Yes')->where('rows.0.leader', 'Meera Nair')
            ->where('rows.0.competition', 'DV, Kangduo')->where('rows.0.doi', 'Innovator')->where('rows.0.probability', 10)->where('rows.0.weighted', 18000000)
            ->where('totals.byStage.0.count', 1));
        $this->as($this->other)->get('/opportunities/robotic-report')->assertInertia(fn (Assert $p) => $p->has('rows', 0));

        $csv = $this->as($this->rm)->get('/opportunities/robotic-report?format=csv')->assertOk()->streamedContent();
        $this->assertStringStartsWith('Opportunity,Title,"Product / system",Account,HCP,Country,City,"City type",Hotspot', $csv);
        $this->assertStringContainsString('"DV, Kangduo"', $csv);
    }
}
