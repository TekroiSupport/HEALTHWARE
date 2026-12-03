<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Event;
use App\Models\Lead;
use App\Models\LeadTransfer;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\SapPartner;
use App\Models\User;
use App\Notifications\Escalation;
use App\Notifications\LeadAssigned;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EventsTest extends TestCase
{
    use RefreshDatabase;

    private User $mkt;

    private User $support;

    private User $rmSouth;

    private User $rmWest;

    private User $execHyd;

    private User $execPune;

    private Region $west;

    private Cluster $hyd;

    private Cluster $pune;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $this->west = Region::create(['name' => 'West']);
        $this->hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->pune = Cluster::create(['region_id' => $this->west->id, 'name' => 'Pune']);
        DB::table('pin_cluster_map')->insert(['pin' => '500034', 'cluster_id' => $this->hyd->id]);
        DB::table('city_cluster_map')->insert(['city' => 'pune', 'cluster_id' => $this->pune->id]);

        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rmSouth = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id, 'name' => 'Meera Nair']);
        $this->rmSouth->regions()->attach($south);
        $this->rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id, 'name' => 'Rahul Desai']);
        $this->rmWest->regions()->attach($this->west);
        $this->execHyd = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id]);
        $this->execHyd->clusters()->attach($this->hyd);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmWest->id, 'name' => 'Sneha Patil']);
        $this->execPune->clusters()->attach($this->pune);
        $this->mkt = User::factory()->role(Role::Marketing)->create();
        $this->support = User::factory()->role(Role::Support)->create();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function event(array $over = []): Event
    {
        return Event::create(array_merge(['company' => 'HWPL', 'name' => 'USICON 2027', 'type' => 'CONFERENCE', 'starts_on' => '2027-01-22', 'ends_on' => '2027-01-25',
            'city' => 'Hyderabad', 'cost' => 400000, 'products' => ['BK_ULTRASOUND']], $over));
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('usicon-leads.csv', "contact_name,mobile,email,specialty,hospital_name,city,pin,product_interest,remarks\n".$body);
    }

    private function lead(Cluster $c, ?User $owner, array $over = []): Lead
    {
        return Lead::create(array_merge(['company' => 'HWPL', 'contact_name' => 'Dr. X', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY', 'hospital_name' => 'H',
            'city' => $c->name, 'cluster_id' => $c->id, 'product_interest' => 'BK_ULTRASOUND', 'source' => 'WEBSITE', 'status' => $owner ? 'ASSIGNED' : 'NEW', 'owner_id' => $owner?->id], $over));
    }

    public function test_marketing_creates_events_others_read_them(): void
    {
        $valid = ['name' => 'USICON 2027', 'type' => 'CONFERENCE', 'starts_on' => '2027-01-22', 'ends_on' => '2027-01-25', 'city' => 'Hyderabad',
            'organiser' => 'Urological Society of India', 'products' => ['BK_ULTRASOUND', 'DORNIER_DELTA'], 'cost' => 400000];

        $this->as($this->execHyd)->post('/events', $valid)->assertForbidden();
        $this->as(User::factory()->role(Role::Admin)->create())->post('/events', $valid)->assertForbidden();
        $this->as($this->mkt)->post('/events', [...$valid, 'ends_on' => '2027-01-21'])->assertSessionHasErrors(['ends_on' => 'The last day cannot be before the first.']);
        $this->as($this->mkt)->post('/events', [...$valid, 'type' => 'PARTY', 'products' => ['NOPE']])->assertSessionHasErrors(['type', 'products.0']);
        $this->as($this->mkt)->post('/events', $valid)->assertSessionHasNoErrors();

        $e = Event::sole();
        $this->as($this->execHyd)->get('/events?month=2027-01')->assertInertia(fn (Assert $p) => $p->component('Events/Index')
            ->where('list.0.name', 'USICON 2027')->where('list.0.dates', '22 Jan – 25 Jan 2027')->where('canManage', false)
            ->where('days', fn ($days) => collect($days)->firstWhere('date', '2027-01-24')['events'][0]['id'] === $e->id));
        $this->as($this->execHyd)->get("/events/{$e->id}")->assertInertia(fn (Assert $p) => $p->where('event.products', ['BK ultrasound', 'Dornier Delta III Pro'])->where('defaultSource', 'CONFERENCE'));
    }

    public function test_a_lead_tagged_to_an_event_keeps_it_on_its_opportunity(): void
    {
        $e = $this->event();
        $this->as($this->execHyd)->post('/leads', ['contact_name' => 'Dr. Ramesh Kumar', 'mobile' => '9848012345', 'specialty' => 'UROLOGY', 'hospital_name' => 'Lotus',
            'city' => 'Hyderabad', 'pin' => '500034', 'product_interest' => 'BK_ULTRASOUND', 'source' => 'CONFERENCE', 'event_id' => $e->id])->assertSessionHasNoErrors();
        $lead = Lead::sole();
        $this->assertSame($e->id, $lead->event_id);

        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Lotus', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
        $o = app(Opportunities::class)->create($this->execHyd, [
            'title' => 'bk5000', 'account_id' => $account->id, 'contact_name' => 'Dr. Ramesh Kumar', 'principal_id' => Principal::where('code', 'BK')->value('id'),
            'channel' => 'direct', 'expected_value' => 2800000, 'expected_close_on' => '2027-03-31', 'source' => 'CONFERENCE',
        ], [['product' => 'BK_ULTRASOUND', 'description' => 'bk5000', 'quantity' => 1, 'unit_value' => 2800000]], $lead);
        $this->assertSame($e->id, $o->event_id);

        $this->as($this->execHyd)->post('/leads', ['contact_name' => 'Dr. B', 'mobile' => '9848012346', 'specialty' => 'UROLOGY', 'hospital_name' => 'Lotus',
            'city' => 'Hyderabad', 'product_interest' => 'BK_ULTRASOUND', 'source' => 'CONFERENCE', 'event_id' => 999])->assertSessionHasErrors('event_id');
    }

    public function test_the_lead_file_is_checked_row_by_row(): void
    {
        $e = $this->event();
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Lotus Hospitals', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
        $this->lead($this->hyd, $this->execHyd, ['mobile' => '+919848000001', 'contact_name' => 'Dr. Already']);
        SapPartner::create(['card_code' => 'L13580', 'name' => 'ILS Hospital', 'card_type' => 'L', 'cellular' => '9848000002']);

        $file = $this->csv(implode("\n", [
            'Dr. Ramesh Kumar,98480 12345,,Urology,Lotus Hospitals,Hyderabad,500034,BK ultrasound,Met at the stall',   // 2 saved, hospital linked
            'Dr. Sneha Rao,98480 12346,,urology,Ruby Hall,Pune,,BK ultrasound,',                                      // 3 saved, routed by city
            'Dr. Far Away,98480 12347,,Urology,City Clinic,Raipur,492001,BK ultrasound,',                              // 4 saved, not routed
            ',98480 12348,,Urology,X,Hyderabad,,Lithotripter,',                                                          // 5 rejected: name, product
            'Dr. Already,98480 00001,,Urology,H,Hyderabad,,BK ultrasound,',                                             // 6 rejected: known lead
            'Dr. In SAP,98480 00002,,Urology,ILS,Raipur,,BK ultrasound,',                                               // 7 rejected: known in SAP
            'Dr. Twice,98480 12345,,Urology,Lotus,Hyderabad,,BK ultrasound,',                                           // 8 rejected: same as line 2
        ]));

        $this->as($this->execHyd)->post("/events/{$e->id}/uploads", ['file' => $file, 'source' => 'CONFERENCE'])->assertForbidden();
        $this->as($this->mkt)->post("/events/{$e->id}/uploads", ['file' => $file, 'source' => 'CONFERENCE'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Saved 3 of 7 leads, 1 waiting for Sales Ops to route them; 4 rejected: download them, fix and upload again.');

        $saved = Lead::where('event_id', $e->id)->orderBy('id')->get();
        $this->assertSame(['Dr. Ramesh Kumar', 'Dr. Sneha Rao', 'Dr. Far Away'], $saved->pluck('contact_name')->all());
        $this->assertSame([$account->id, null, null], $saved->pluck('account_id')->all(), 'the clearly matching hospital is linked');
        $this->assertSame([$this->hyd->id, $this->pune->id, null], $saved->pluck('cluster_id')->all());
        $this->assertSame(['NEW', 'NEW', 'NEW'], $saved->map(fn ($l) => $l->status->value)->all(), 'waiting for the RM to assign');
        $this->assertSame('CONFERENCE', $saved[0]->source);

        $upload = $e->uploads()->sole();
        $rejected = collect($upload->rejections)->keyBy('line');
        $this->assertSame(['Name is missing.', 'Unknown product interest "Lithotripter".'], $rejected[5]['reasons']);
        $this->assertStringStartsWith('Already known: Dr. Already', $rejected[6]['reasons'][0]);
        $this->assertStringContainsString('L13580 · Lead in SAP', $rejected[7]['reasons'][0]);
        $this->assertSame(['Same mobile or email as line 2 of this file.'], $rejected[8]['reasons']);

        $csv = $this->as($this->mkt)->get("/events/{$e->id}/uploads/{$upload->id}/rejected")->assertOk()->streamedContent();
        $this->assertStringContainsString('8,"Dr. Twice","Same mobile or email as line 2 of this file."', $csv);

        // a file with the wrong columns saves nothing
        $bad = UploadedFile::fake()->createWithContent('x.csv', "name,phone\nA,1\n");
        $this->as($this->mkt)->post("/events/{$e->id}/uploads", ['file' => $bad, 'source' => 'CONFERENCE'])->assertSessionHasErrors('file');
        $this->assertSame(3, Lead::count() - 1);
    }

    public function test_the_event_report_counts_what_the_event_brought(): void
    {
        $e = $this->event();
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Lotus', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
        $this->lead($this->hyd, $this->execHyd, ['event_id' => $e->id, 'status' => 'QUALIFIED']);
        $this->lead($this->hyd, $this->execHyd, ['event_id' => $e->id, 'mobile' => '+919000000002', 'status' => 'CONVERTED']);
        $this->lead($this->hyd, null, ['event_id' => $e->id, 'mobile' => '+919000000003']);
        $this->lead($this->hyd, null, ['event_id' => $e->id, 'mobile' => '+919000000004', 'cluster_id' => null]);
        foreach (['F' => 2800000, 'E' => 900000, 'C' => 500000] as $stage => $value) {
            Opportunity::forceCreate(['company' => 'HWPL', 'title' => "Opp {$stage}", 'account_id' => $account->id, 'principal_id' => Principal::where('code', 'BK')->value('id'),
                'channel' => 'direct', 'stage' => $stage, 'expected_value' => $value, 'expected_close_on' => '2027-03-31', 'source' => 'CONFERENCE',
                'owner_id' => $this->execHyd->id, 'event_id' => $e->id]);
        }

        $this->as($this->rmSouth)->get("/events/{$e->id}")->assertInertia(fn (Assert $p) => $p
            ->where('report.leads', 4)->where('report.assigned', 2)->where('report.qualified', 2)->where('report.unrouted', 1)
            ->where('report.opportunities', 3)->where('report.won', 1)->where('report.lost', 1)
            ->where('report.wonValue', 2800000)->where('report.pipeline', 500000)
            ->where('report.perLead', 100000)->where('report.perOrder', 400000));
    }

    public function test_sales_ops_routes_leads_in_no_cluster(): void
    {
        $l = $this->lead($this->hyd, null, ['cluster_id' => null, 'contact_name' => 'Dr. Raipur', 'city' => 'Raipur']);

        $this->as($this->rmSouth)->get('/leads?queue=unrouted')->assertForbidden();
        $this->as($this->support)->get('/leads')->assertInertia(fn (Assert $p) => $p->where('queues.unrouted', 1));
        $this->as($this->support)->get('/leads?queue=unrouted')->assertInertia(fn (Assert $p) => $p->component('Leads/Queue')->where('rows.0.name', 'Dr. Raipur'));
        $this->as($this->support)->get("/leads/{$l->id}")->assertInertia(fn (Assert $p) => $p->has('routeClusters', 2)->where('lead.cluster', 'waiting for Sales Ops'));

        $this->as($this->rmSouth)->post("/leads/{$l->id}/route", ['cluster_id' => $this->hyd->id])->assertForbidden();
        $this->as($this->support)->post("/leads/{$l->id}/route", ['cluster_id' => $this->hyd->id])->assertSessionHasNoErrors();
        $this->assertSame($this->hyd->id, $l->refresh()->cluster_id);
        $this->as($this->rmSouth)->get("/leads/{$l->id}")->assertOk();   // now in the RM's region
    }

    public function test_a_lead_goes_to_another_region_only_when_both_rms_agree(): void
    {
        $l = $this->lead($this->hyd, $this->execHyd, ['contact_name' => 'Dr. Moved']);

        $this->as($this->execHyd)->post("/leads/{$l->id}/transfer", ['to_region_id' => $this->west->id, 'reason' => 'x'])->assertSessionHasErrors(['to_region_id' => 'Only the Regional Manager sends a lead to another region.']);
        $this->as($this->rmSouth)->post("/leads/{$l->id}/transfer", ['to_region_id' => $this->hyd->region_id, 'reason' => 'x'])->assertSessionHasErrors(['to_region_id' => 'That is your own region: assign the lead instead.']);
        $this->as($this->rmSouth)->post("/leads/{$l->id}/transfer", ['to_region_id' => $this->west->id])->assertSessionHasErrors(['reason' => 'Say why the lead belongs to that region.']);

        Notification::fake();
        $this->as($this->rmSouth)->post("/leads/{$l->id}/transfer", ['to_region_id' => $this->west->id, 'reason' => 'The hospital is buying through its Pune office'])->assertSessionHasNoErrors();
        Notification::assertSentTo($this->rmWest, Escalation::class);
        $this->as($this->rmSouth)->post("/leads/{$l->id}/transfer", ['to_region_id' => $this->west->id, 'reason' => 'again'])->assertSessionHasErrors(['to_region_id' => 'A transfer of this lead is already waiting.']);
        $this->as($this->rmSouth)->get("/leads/{$l->id}")->assertInertia(fn (Assert $p) => $p->where('transfer.region', 'West'));

        $t = LeadTransfer::sole();
        $this->as($this->rmSouth)->post("/lead-transfers/{$t->id}", ['action' => 'approve', 'owner_id' => $this->execHyd->id])->assertForbidden();
        $this->as($this->rmWest)->get('/leads?queue=transfers')->assertInertia(fn (Assert $p) => $p->where('rows.0.name', 'Dr. Moved')->where('rows.0.from', 'South')->where('assignees.0.name', 'Sneha Patil'));
        $this->as($this->rmWest)->post("/lead-transfers/{$t->id}", ['action' => 'approve', 'owner_id' => $this->execHyd->id])->assertSessionHasErrors(['owner_id' => 'Choose a Sales Exec in your team.']);
        $this->as($this->rmWest)->post("/lead-transfers/{$t->id}", ['action' => 'approve', 'owner_id' => $this->execPune->id])->assertSessionHasNoErrors();

        $this->assertSame($this->execPune->id, $l->refresh()->owner_id);
        $this->assertSame('APPROVED', $t->refresh()->status);
        Notification::assertSentTo($this->execPune, LeadAssigned::class);
        Notification::assertSentTo($this->rmSouth, Escalation::class, fn ($n) => str_contains($n->title, 'Lead taken'));
        $this->as($this->rmWest)->post("/lead-transfers/{$t->id}", ['action' => 'reject', 'remarks' => 'x'])->assertForbidden();
    }

    public function test_a_refused_transfer_needs_a_reason_and_leaves_the_lead(): void
    {
        $l = $this->lead($this->hyd, $this->execHyd);
        $this->as($this->rmSouth)->post("/leads/{$l->id}/transfer", ['to_region_id' => $this->west->id, 'reason' => 'Pune office']);
        $t = LeadTransfer::sole();

        $this->as($this->rmWest)->post("/lead-transfers/{$t->id}", ['action' => 'reject'])->assertSessionHasErrors(['remarks' => 'Say why the lead is not taken.']);
        $this->as($this->rmWest)->post("/lead-transfers/{$t->id}", ['action' => 'reject', 'remarks' => 'Purchase is decided in Hyderabad'])->assertSessionHasNoErrors();
        $this->assertSame([$this->execHyd->id, 'REJECTED'], [$l->refresh()->owner_id, $t->refresh()->status]);
        $this->as($this->rmSouth)->get("/leads/{$l->id}")->assertInertia(fn (Assert $p) => $p->where('transfer', null)
            ->where('lead.history.0.text', 'Transfer to another region')->where('lead.history.0.remarks', 'Not taken by West: Purchase is decided in Hyderabad'));
    }

    public function test_the_single_lead_form_also_finds_the_hospital_and_sap(): void
    {
        Account::forceCreate(['company' => 'HWPL', 'name' => 'Lotus Hospitals Pvt Ltd', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
        $this->as($this->execHyd)->post('/leads', ['contact_name' => 'Dr. New', 'mobile' => '9848012399', 'specialty' => 'UROLOGY', 'hospital_name' => 'Lotus Hospital',
            'city' => 'Hyderabad', 'pin' => '500034', 'product_interest' => 'BK_ULTRASOUND', 'source' => 'WEBSITE'])
            ->assertSessionHas('duplicates', fn ($d) => $d[0]['kind'] === 'account' && str_contains($d[0]['detail'], 'Same name in the same city'));
    }
}
