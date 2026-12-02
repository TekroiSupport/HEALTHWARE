<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OpportunitiesTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rmSouth;

    private User $execHyd;

    private User $execPune;

    private Account $sunrise;

    private Account $ruby;

    private Principal $dornier;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->dornier = Principal::where('code', 'DORNIER')->sole();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rmSouth = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rmSouth->regions()->attach($south);
        $this->execHyd = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id, 'name' => 'Anand Rao']);
        $this->execHyd->clusters()->attach($hyd);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id]);
        $this->execPune->clusters()->attach($pune);

        $this->sunrise = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $this->ruby = Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruby Hall', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Pune', 'cluster_id' => $pune->id]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Dornier Delta III Pro · ESWL', 'account_id' => $this->sunrise->id, 'contact_name' => 'Dr. Venkat Rao',
            'principal_id' => $this->dornier->id, 'channel' => 'direct', 'expected_value' => 7630000,
            'expected_close_on' => now()->addMonths(3)->toDateString(), 'source' => 'CONFERENCE',
            'lines' => [['product' => 'DORNIER_DELTA', 'description' => 'Delta III Pro lithotripter', 'quantity' => 1, 'unit_value' => 7300000],
                ['product' => 'DORNIER_DELTA', 'description' => 'Installation kit', 'quantity' => 1, 'unit_value' => 330000]],
        ], $overrides);
    }

    private function create(User $as, array $overrides = []): Opportunity
    {
        $this->as($as)->post('/opportunities', $this->valid($overrides))->assertSessionHasNoErrors();

        return Opportunity::latest('id')->first();
    }

    public function test_create_at_stage_a_with_bom_lines(): void
    {
        $o = $this->create($this->execHyd);

        $this->assertSame('A', $o->stage->value);
        $this->assertSame($this->execHyd->id, $o->owner_id);
        $this->assertSame('CONFERENCE', $o->source);
        $this->assertSame(2, $o->lines()->count());
        $this->assertSame('created', $o->history()->sole()->kind);
        $this->assertEqualsWithDelta(763000.0, $o->weightedValue(), 0.01, 'A counts 10%');
    }

    public function test_stage_a_needs_everything(): void
    {
        $this->as($this->execHyd)->post('/opportunities', $this->valid([
            'contact_name' => null, 'principal_id' => null, 'expected_value' => 0, 'expected_close_on' => null, 'lines' => [],
        ]))->assertSessionHasErrors(['contact_name', 'principal_id', 'expected_value', 'expected_close_on', 'lines']);

        $this->as($this->execHyd)->post('/opportunities', $this->valid(['lines' => [['product' => 'DORNIER_DELTA', 'description' => '', 'quantity' => 0]]]))
            ->assertSessionHasErrors(['lines.0.description' => 'Describe each line.', 'lines.0.quantity' => 'Quantity must be more than 0.']);

        $this->as($this->execHyd)->post('/opportunities', $this->valid(['account_id' => $this->ruby->id]))
            ->assertSessionHasErrors(['account_id' => 'Choose an account you can see.']);
        $this->assertSame(0, Opportunity::count());
    }

    public function test_the_contact_can_be_a_doctor_at_the_account_only(): void
    {
        $doc = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha Reddy', 'specialty' => 'UROLOGY']);
        $doc->accounts()->attach($this->sunrise->id, ['is_primary' => true]);
        $elsewhere = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Other', 'specialty' => 'UROLOGY']);
        $elsewhere->accounts()->attach($this->ruby->id, ['is_primary' => true]);

        $this->as($this->execHyd)->post('/opportunities', $this->valid(['doctor_id' => $elsewhere->id, 'contact_name' => null]))
            ->assertSessionHasErrors(['doctor_id' => 'Choose a doctor at this account.']);

        $o = $this->create($this->execHyd, ['doctor_id' => $doc->id, 'contact_name' => null]);
        $this->assertSame('Dr. Kavitha Reddy', $o->contact());
    }

    public function test_converting_a_qualified_lead(): void
    {
        $lead = Lead::create(['company' => 'HWPL', 'contact_name' => 'Dr. Venkat Rao', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY',
            'account_id' => $this->sunrise->id, 'city' => 'Hyderabad', 'cluster_id' => $this->sunrise->cluster_id, 'product_interest' => 'DORNIER_DELTA',
            'source' => 'WEBSITE', 'status' => 'PROFILED', 'owner_id' => $this->execHyd->id]);

        $this->as($this->execHyd)->get("/opportunities/new?lead={$lead->id}")->assertRedirect("/leads/{$lead->id}");

        $lead->update(['status' => 'QUALIFIED', 'follow_up_on' => now()->addWeek()]);
        $this->as($this->execHyd)->get("/opportunities/new?lead={$lead->id}")->assertInertia(fn (Assert $p) => $p
            ->where('lead.name', 'Dr. Venkat Rao')
            ->where('defaults.account_id', $this->sunrise->id)
            ->where('defaults.lines.0.product', 'DORNIER_DELTA'));

        $this->as($this->execHyd)->post('/opportunities', $this->valid(['lead_id' => $lead->id, 'source' => null]))
            ->assertSessionHas('status', 'Lead converted. The opportunity is at stage A.');

        $o = Opportunity::sole();
        $this->assertSame('WEBSITE', $o->source, 'the lead source carries over');
        $this->assertSame($lead->id, $o->lead_id);
        $lead->refresh();
        $this->assertSame('CONVERTED', $lead->status->value);
        $this->assertSame($o->id, $lead->opportunity_id);
        $this->assertNull($lead->follow_up_on);
        $this->assertSame('CONVERTED', $lead->history()->latest('id')->first()->to_status);
    }

    public function test_stages_ahead_say_what_is_missing_and_refuse(): void
    {
        $o = $this->create($this->execHyd);

        $this->as($this->execHyd)->get("/opportunities/{$o->id}")->assertInertia(fn (Assert $p) => $p
            ->where('moves.0.stage', 'B')
            ->where('moves.0.missing', ['Approved demo booking linked (arrives with the Demos module)'])
            ->where('moves.1.stage', 'C')
            ->where('moves.2.stage', 'E')
            ->where('moves.2.missing', []));

        $this->as($this->execHyd)->post("/opportunities/{$o->id}/move", ['stage' => 'C'])->assertSessionHasErrors('stage');
        $this->as($this->execHyd)->post("/opportunities/{$o->id}/move", ['stage' => 'D'])
            ->assertSessionHasErrors(['stage' => 'An opportunity in A Prospect cannot move to D Negotiation.']);
        $this->assertSame('A', $o->refresh()->stage->value);
    }

    public function test_lost_and_reopened(): void
    {
        $o = $this->create($this->execHyd);
        $move = fn (User $u, array $d) => $this->as($u)->post("/opportunities/{$o->id}/move", $d);

        $move($this->execHyd, ['stage' => 'E', 'loss_reason' => 'COMPETITOR'])->assertSessionHasErrors('stage');
        $move($this->execHyd, ['stage' => 'E', 'loss_reason' => 'COMPETITOR', 'competitor' => 'OLYMPUS'])->assertSessionHasNoErrors();

        $o->refresh();
        $this->assertSame('E', $o->stage->value);
        $this->assertSame('A', $o->stage_before_close->value);
        $this->assertNotNull($o->closed_at);

        // closed: no edits, only the RM reopens, with a reason
        $this->as($this->execHyd)->put("/opportunities/{$o->id}", $this->valid())->assertSessionHasErrors('stage');
        $move($this->execHyd, ['stage' => 'A', 'reopen_reason' => 'x'])->assertSessionHasErrors('stage');
        $move($this->rmSouth, ['stage' => 'A'])->assertSessionHasErrors(['stage' => 'Reason for reopening']);
        $move($this->rmSouth, ['stage' => 'A', 'reopen_reason' => 'Hospital reopened the tender'])->assertSessionHasNoErrors();

        $o->refresh();
        $this->assertSame('A', $o->stage->value);
        $this->assertNull($o->loss_reason);
        $this->assertNull($o->closed_at);
        $this->as($this->execHyd)->get("/opportunities/{$o->id}")->assertInertia(fn (Assert $p) => $p
            ->where('opportunity.history.0.text', 'E Lost / Cancelled → A Prospect')
            ->where('opportunity.history.0.by', 'Meera Nair')
            ->where('opportunity.history.1.text', 'A Prospect → E Lost / Cancelled · Lost to Competitor · Olympus'));
    }

    public function test_editing_keeps_stage_a_complete_and_records_bom_changes(): void
    {
        $o = $this->create($this->execHyd);

        $this->as($this->execHyd)->put("/opportunities/{$o->id}", $this->valid(['lines' => []]))->assertSessionHasErrors('lines');

        $this->as($this->execHyd)->put("/opportunities/{$o->id}", $this->valid([
            'account_id' => $this->ruby->id, // ignored: the account does not change
            'lines' => [['product' => 'DORNIER_DELTA', 'description' => 'Delta III Pro lithotripter', 'quantity' => 2]],
        ]))->assertSessionHasNoErrors();

        $o->refresh();
        $this->assertSame($this->sunrise->id, $o->account_id);
        $this->assertSame(1, $o->lines()->count());
        $this->assertSame(['created', 'bom'], $o->history()->orderBy('id')->pluck('kind')->all());

        // saving without a BOM change writes no history
        $this->as($this->execHyd)->put("/opportunities/{$o->id}", $this->valid(['title' => 'Renamed', 'lines' => [['product' => 'DORNIER_DELTA', 'description' => 'Delta III Pro lithotripter', 'quantity' => 2]]]));
        $this->assertSame(2, $o->history()->count());
    }

    public function test_visibility_and_who_may_work(): void
    {
        $mine = $this->create($this->execHyd);
        $theirs = $this->create($this->execPune, ['account_id' => $this->ruby->id]);

        $this->as($this->execHyd)->get("/opportunities/{$theirs->id}")->assertNotFound();
        $this->as($this->execPune)->post("/opportunities/{$mine->id}/move", ['stage' => 'E', 'loss_reason' => 'BUDGET'])->assertNotFound();
        $this->as($this->nsm)->get("/opportunities/{$theirs->id}")->assertOk();

        $colleague = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id]);
        $colleague->clusters()->attach($this->sunrise->cluster_id);
        $this->as($colleague)->get("/opportunities/{$mine->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('moves', [])->where('canEdit', false));
        $this->as($colleague)->post("/opportunities/{$mine->id}/move", ['stage' => 'E', 'loss_reason' => 'BUDGET'])->assertForbidden();

        $admin = User::factory()->role(Role::Admin)->create();
        $this->as($admin)->post('/opportunities', $this->valid())->assertForbidden();
        $this->as($admin)->post("/opportunities/{$mine->id}/move", ['stage' => 'E', 'loss_reason' => 'BUDGET'])->assertForbidden();
    }

    public function test_board_and_list_and_totals(): void
    {
        $this->create($this->execHyd, ['expected_value' => 1000000]);
        $lost = $this->create($this->execHyd, ['expected_value' => 500000]);
        $this->as($this->execHyd)->post("/opportunities/{$lost->id}/move", ['stage' => 'E', 'loss_reason' => 'BUDGET']);

        $this->as($this->execHyd)->get('/opportunities')->assertInertia(fn (Assert $p) => $p
            ->component('Opportunities/Index')
            ->where('totals.total', 2)
            ->where('totals.open', 1)
            ->where('totals.openValue', 1000000)
            ->where('totals.weighted', 100000)
            ->where('columns.0.stage', 'A')
            ->where('columns.0.count', 1)
            ->where('columns.5.stage', 'E')
            ->where('columns.5.count', 1));

        $this->as($this->execHyd)->get('/opportunities?view=list&stage=E')->assertInertia(fn (Assert $p) => $p
            ->has('list.data', 1)
            ->where('list.data.0.stageLabel', 'Lost / Cancelled'));
    }

    public function test_the_account_page_lists_its_opportunities(): void
    {
        $this->create($this->execHyd);

        $this->as($this->execHyd)->get("/accounts/{$this->sunrise->id}")->assertInertia(fn (Assert $p) => $p
            ->where('opportunities.0.title', 'Dornier Delta III Pro · ESWL')
            ->where('opportunities.0.stage', 'A'));
    }
}
