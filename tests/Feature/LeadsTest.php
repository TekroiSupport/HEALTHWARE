<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use App\Notifications\LeadAssigned;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeadsTest extends TestCase
{
    use RefreshDatabase;

    private Cluster $hyderabad;

    private Cluster $pune;

    private User $nsm;

    private User $rmSouth;

    private User $execHyd;

    private User $execHyd2;

    private User $execPune;

    private User $marketing;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $this->hyderabad = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        DB::table('pin_cluster_map')->insert(['pin' => '500034', 'cluster_id' => $this->hyderabad->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rmSouth = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rmSouth->regions()->attach($south);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $rmWest->regions()->attach($west);
        $this->execHyd = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id, 'name' => 'Anand Rao']);
        $this->execHyd->clusters()->attach($this->hyderabad);
        $this->execHyd2 = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id, 'name' => 'Lakshmi Iyer']);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id]);
        $this->execPune->clusters()->attach($this->pune);
        $this->marketing = User::factory()->role(Role::Marketing)->create();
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
            'contact_name' => 'Dr. Ramesh Kumar', 'mobile' => '98480 12345', 'specialty' => 'UROLOGY',
            'hospital_name' => 'Lotus Hospitals', 'city' => 'Hyderabad', 'pin' => '500034',
            'product_interest' => 'BK_ULTRASOUND', 'source' => 'CONFERENCE',
        ], $overrides);
    }

    private function lead(?User $owner, Cluster $cluster, string $status = 'ASSIGNED', array $extra = []): Lead
    {
        return Lead::create(array_merge([
            'company' => 'HWPL', 'contact_name' => 'Dr. X', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY',
            'hospital_name' => 'H', 'city' => $cluster->name, 'cluster_id' => $cluster->id, 'product_interest' => 'BK_ULTRASOUND',
            'source' => 'WEBSITE', 'status' => $status, 'owner_id' => $owner?->id,
        ], $extra));
    }

    public function test_an_execs_own_lead_is_theirs_at_once(): void
    {
        $this->as($this->execHyd)->post('/leads', $this->valid())
            ->assertSessionHas('status', 'Lead saved. It is yours.');

        $lead = Lead::sole();
        $this->assertSame('ASSIGNED', $lead->status->value);
        $this->assertSame($this->execHyd->id, $lead->owner_id);
        $this->assertSame($this->hyderabad->id, $lead->cluster_id, 'from the PIN code');
        $this->assertSame('+919848012345', $lead->mobile);
        $this->assertSame('created', $lead->history()->sole()->kind);
    }

    public function test_a_marketing_lead_waits_for_the_rm(): void
    {
        $this->as($this->marketing)->post('/leads', $this->valid())
            ->assertSessionHas('status', 'Lead saved. It waits for the Regional Manager to assign it.');

        $lead = Lead::sole();
        $this->assertSame('NEW', $lead->status->value);
        $this->assertNull($lead->owner_id);
    }

    public function test_required_fields(): void
    {
        $this->as($this->execHyd)->post('/leads', $this->valid(['mobile' => null, 'email' => null, 'specialty' => null, 'hospital_name' => null, 'product_interest' => null]))
            ->assertSessionHasErrors([
                'mobile' => 'Give a mobile number or an email.',
                'specialty' => 'Choose the specialty, or the role for a non-clinician.',
                'hospital_name' => 'Choose the hospital or type its name.',
                'product_interest',
            ]);

        $this->as($this->execHyd)->post('/leads', $this->valid(['pin' => '560001', 'city' => 'Bengaluru']))
            ->assertSessionHasErrors(['cluster_id' => 'The PIN code is not in the territory list yet: choose the cluster.']);

        $this->as($this->execHyd)->post('/leads', $this->valid(['source' => 'OTHER']))->assertSessionHasErrors('remarks');
        $this->assertSame(0, Lead::count());
    }

    public function test_a_non_clinician_lead_with_an_existing_account(): void
    {
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyderabad->id]);

        $this->as($this->execHyd)->post('/leads', $this->valid(['specialty' => null, 'contact_role' => 'PURCHASE', 'hospital_name' => null, 'account_id' => $account->id, 'cluster_id' => $this->hyderabad->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Sunrise', Lead::sole()->hospital());

        // someone else's account cannot be picked
        $ruby = Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruby', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Pune', 'cluster_id' => $this->pune->id]);
        $this->as($this->execHyd)->post('/leads', $this->valid(['account_id' => $ruby->id, 'mobile' => '9000000009']))->assertSessionHasErrors('account_id');
    }

    public function test_same_mobile_as_a_doctor_or_open_lead_needs_confirming(): void
    {
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Ramesh Kumar', 'specialty' => 'UROLOGY', 'mobile' => '+919848012345']);
        $doctor->accounts()->attach(Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyderabad->id])->id, ['is_primary' => true]);

        $this->as($this->execHyd)->post('/leads', $this->valid())
            ->assertSessionHas('duplicates', fn ($d) => $d[0]['kind'] === 'doctor' && $d[0]['name'] === 'Dr. Ramesh Kumar');
        $this->assertSame(0, Lead::count());

        $this->as($this->execHyd)->post('/leads', $this->valid(['duplicate_reason' => 'Different doctor, shared clinic phone']))->assertSessionHasNoErrors();
        $this->assertSame(1, Lead::count());

        // a closed lead is not a duplicate
        Lead::query()->update(['status' => 'CLOSED']);
        $doctor->update(['mobile' => null]);
        $this->as($this->execHyd)->post('/leads', $this->valid())->assertSessionMissing('duplicates');
        $this->assertSame(2, Lead::count());
    }

    public function test_who_sees_which_leads(): void
    {
        $this->lead($this->execHyd, $this->hyderabad, extra: ['contact_name' => 'Mine']);
        $this->lead(null, $this->hyderabad, 'NEW', ['contact_name' => 'Unassigned in my cluster']);
        $this->lead($this->execPune, $this->pune, extra: ['contact_name' => 'Pune']);

        $names = function (User $u) {
            $out = [];
            $this->as($u)->get('/leads?view=list')->assertInertia(function (Assert $p) use (&$out) {
                $out = array_column($p->toArray()['props']['leads']['data'], 'name');
            });
            sort($out);

            return $out;
        };

        $this->assertSame(['Mine', 'Unassigned in my cluster'], $names($this->execHyd));
        $this->assertSame(['Pune'], $names($this->execPune));
        $this->assertSame(['Mine', 'Pune', 'Unassigned in my cluster'], $names($this->nsm));
        $this->as($this->execHyd)->get('/leads/'.Lead::where('contact_name', 'Pune')->value('id'))->assertNotFound();
    }

    public function test_the_rm_sees_cluster_cards_and_the_inbox_and_assigns(): void
    {
        $lead = $this->lead(null, $this->hyderabad, 'NEW', ['contact_name' => 'Dr. Meenakshi S.']);

        $this->as($this->rmSouth)->get('/leads')->assertInertia(fn (Assert $p) => $p
            ->component('Leads/Clusters')
            ->where('counts.unassigned', 1)
            ->where('clusters.0.name', 'Hyderabad')
            ->where('clusters.0.unassigned', 1)
            ->where('inbox.0.name', 'Dr. Meenakshi S.')
            ->where('inbox.0.assignees.0.id', $this->execHyd->id) // covers Hyderabad: suggested first
            ->where('inbox.0.assignees.0.covers', true)
            ->has('inbox.0.assignees', 2));                         // his team only

        $this->as($this->rmSouth)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execHyd->id])
            ->assertSessionHas('status', 'Lead assigned to Anand Rao.');

        $lead->refresh();
        $this->assertSame('ASSIGNED', $lead->status->value);
        $this->assertSame($this->execHyd->id, $lead->owner_id);
        $this->assertNotNull($lead->assigned_at);

        $note = $this->execHyd->notifications()->sole();
        $this->assertSame(LeadAssigned::class, $note->type);
        $this->assertSame('New lead: Dr. Meenakshi S.', $note->data['title']);

        $this->as($this->execHyd)->get('/')->assertInertia(fn (Assert $p) => $p
            ->where('unreadNotifications', 1)
            ->where('notifications.0.title', 'New lead: Dr. Meenakshi S.'));
        $this->as($this->execHyd)->get("/notifications/{$note->id}")->assertRedirect("/leads/{$lead->id}");
        $this->assertNotNull($note->refresh()->read_at);
    }

    public function test_assignment_rules(): void
    {
        $lead = $this->lead(null, $this->hyderabad, 'NEW');

        $this->as($this->execHyd)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execHyd->id])->assertForbidden();
        $this->as($this->rmSouth)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execPune->id])
            ->assertSessionHasErrors(['owner_id' => 'Choose a Sales Exec in your team.']);

        $this->as($this->rmSouth)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execHyd->id]);
        $this->as($this->rmSouth)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execHyd2->id])
            ->assertSessionHasErrors(['reason' => 'Say why the lead moves to someone else.']);
        $this->as($this->rmSouth)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execHyd2->id, 'reason' => 'Anand on leave'])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->execHyd2->id, $lead->refresh()->owner_id);
        $this->assertSame(['assigned', 'assigned'], $lead->history()->orderBy('id')->pluck('kind')->all()); // the test lead was made directly, without a 'created' row
        $this->assertSame('Anand on leave', $lead->history()->latest('id')->first()->remarks);

        // the NSM may assign anyone
        $this->as($this->nsm)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execPune->id, 'reason' => 'Moving to Pune'])->assertSessionHasNoErrors();
    }

    public function test_the_whole_life_of_a_lead(): void
    {
        $lead = $this->lead($this->execHyd, $this->hyderabad);
        $move = fn (array $data) => $this->as($this->execHyd)->post("/leads/{$lead->id}/move", $data);

        $move(['status' => 'QUALIFIED'])->assertSessionHasErrors(['status' => 'A lead that is Assigned cannot become Qualified.']);
        $move(['status' => 'CONTACTED'])->assertSessionHasErrors(['communication_type' => 'Say how you contacted them.']);
        $move(['status' => 'CONTACTED', 'communication_type' => 'CALL', 'follow_up_on' => now()->addDays(3)->toDateString()])->assertSessionHasNoErrors();

        $move(['status' => 'PROFILED'])->assertSessionHasErrors('status'); // requirement missing
        $this->as($this->execHyd)->put("/leads/{$lead->id}/profile", ['specialty' => 'UROLOGY', 'hospital_name' => 'H', 'product_interest' => 'DORNIER_DELTA', 'requirement' => 'Replacing 2009 lithotripter'])
            ->assertSessionHasNoErrors();
        $move(['status' => 'PROFILED'])->assertSessionHasNoErrors();

        $move(['status' => 'COLD_CALL', 'cold_call_reason' => 'NO_BUDGET'])->assertSessionHasErrors(['follow_up_on' => 'Set a follow-up date, or close the lead instead.']);
        $move(['status' => 'COLD_CALL', 'cold_call_reason' => 'NO_BUDGET', 'follow_up_on' => now()->addMonths(3)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame('NO_BUDGET', $lead->refresh()->cold_call_reason);

        $move(['status' => 'CONTACTED', 'communication_type' => 'VISIT'])->assertSessionHasNoErrors(); // re-engaged
        $move(['status' => 'CLOSED', 'closure_reason' => 'NOT_INTERESTED'])->assertSessionHasNoErrors();
        $this->assertNull($lead->refresh()->follow_up_on);

        // only the RM reopens
        $move(['status' => 'ASSIGNED', 'remarks' => 'please'])->assertSessionHasErrors('status');
        $this->as($this->rmSouth)->post("/leads/{$lead->id}/move", ['status' => 'ASSIGNED', 'remarks' => 'Budget approved'])->assertSessionHasNoErrors();
        $this->assertSame('ASSIGNED', $lead->refresh()->status->value);
        $this->assertNull($lead->closure_reason);

        $this->assertSame(6, $lead->history()->where('kind', 'status')->count());
        $this->as($this->execHyd)->get("/leads/{$lead->id}")->assertInertia(fn (Assert $p) => $p
            ->where('lead.history.0.text', 'Closed → Assigned')
            ->where('lead.history.0.by', 'Meera Nair')
            ->where('lead.history.0.remarks', 'Budget approved'));
    }

    public function test_reopening_a_lead_with_no_owner_puts_it_back_in_the_inbox(): void
    {
        $lead = $this->lead(null, $this->hyderabad, 'CLOSED');

        $this->as($this->rmSouth)->post("/leads/{$lead->id}/move", ['status' => 'ASSIGNED', 'remarks' => 'Retry'])->assertSessionHasNoErrors();
        $this->assertSame('NEW', $lead->refresh()->status->value);
    }

    public function test_only_the_owner_or_their_manager_works_a_lead(): void
    {
        $lead = $this->lead($this->execHyd2, $this->hyderabad); // in Anand's cluster, but Lakshmi's lead

        $this->as($this->execHyd)->get("/leads/{$lead->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('moves', []));
        $this->as($this->execHyd)->post("/leads/{$lead->id}/move", ['status' => 'CONTACTED', 'communication_type' => 'CALL'])->assertForbidden();
        $this->as($this->execHyd)->put("/leads/{$lead->id}/profile", ['specialty' => 'UROLOGY', 'hospital_name' => 'H', 'product_interest' => 'TOUMAI'])->assertForbidden();
        $this->as($this->rmSouth)->post("/leads/{$lead->id}/move", ['status' => 'CONTACTED', 'communication_type' => 'CALL'])->assertSessionHasNoErrors();
    }

    public function test_admin_cannot_create_or_change_leads(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        $lead = $this->lead($this->execHyd, $this->hyderabad);

        $this->as($admin)->get('/leads/new')->assertForbidden();
        $this->as($admin)->post('/leads', $this->valid())->assertForbidden();
        $this->as($admin)->post("/leads/{$lead->id}/move", ['status' => 'CLOSED'])->assertForbidden();
        $this->as($admin)->post("/leads/{$lead->id}/assign", ['owner_id' => $this->execHyd2->id])->assertForbidden();
    }

    public function test_filters(): void
    {
        $this->lead($this->execHyd, $this->hyderabad, 'COLD_CALL', ['contact_name' => 'Cold', 'follow_up_on' => now()->subDay()->toDateString()]);
        $this->lead($this->execHyd, $this->hyderabad, extra: ['contact_name' => 'Service lead', 'source' => 'SERVICE']);
        $this->lead(null, $this->hyderabad, 'NEW', ['contact_name' => 'Nobody']);

        $names = function (string $q) {
            $out = [];
            $this->as($this->execHyd)->get('/leads?'.$q)->assertInertia(function (Assert $p) use (&$out) {
                $out = array_column($p->toArray()['props']['leads']['data'], 'name');
            });
            sort($out);

            return $out;
        };

        $this->assertSame(['Cold'], $names('filter=cold'));
        $this->assertSame(['Cold'], $names('filter=followups'));
        $this->assertSame(['Service lead'], $names('filter=service'));
        $this->assertSame(['Nobody'], $names('filter=unassigned'));
        $this->assertSame(['Cold', 'Service lead'], $names('filter=mine'));
        $this->assertSame(['Service lead'], $names('q=service'));
    }
}
