<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Cluster;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\SapItem;
use App\Models\SapPartner;
use App\Models\SecondarySale;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Sap\SapSerials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class DealerRequestsTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;

    private User $otherDealer;

    private User $rm;

    private User $rmWest;

    private User $support;

    private User $cae;

    private Cluster $patna;

    private SapSerials $sap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Lookup::seedDefaults();

        $east = Region::create(['name' => 'East']);
        $this->patna = Cluster::create(['region_id' => $east->id, 'name' => 'Patna']);
        DB::table('pin_cluster_map')->insert(['pin' => '800013', 'cluster_id' => $this->patna->id]);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $this->rm->regions()->attach($east);
        $this->rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $this->support = User::factory()->role(Role::Support)->create();
        $this->cae = User::factory()->role(Role::ClinicalApps)->create(['manager_id' => $this->rm->id, 'name' => 'Ravi (CAE)']);
        SapPartner::create(['card_code' => 'C07554', 'name' => 'North East Meditech', 'card_type' => 'C', 'group_code' => 104]);
        SapPartner::create(['card_code' => 'C00100', 'name' => 'Western Surgicals', 'card_type' => 'C', 'group_code' => 104]);
        $this->dealer = User::factory()->role(Role::Dealer)->create(['manager_id' => $this->rm->id, 'dealer_card_code' => 'C07554']);
        $this->otherDealer = User::factory()->role(Role::Dealer)->create(['manager_id' => $this->rmWest->id, 'dealer_card_code' => 'C00100']);
        SapItem::create(['item_code' => 'HWPL20417', 'name' => 'Telescope 30°', 'mrp' => 100000, 'principal_code' => 'RW', 'serial_managed' => true]);
        SapItem::create(['item_code' => 'HWPL90001', 'name' => 'Stone basket', 'mrp' => 9000, 'principal_code' => 'RW', 'serial_managed' => false]);

        // units SAP delivered: two to NEM, one to Western
        $this->sap = new class extends SapSerials
        {
            public bool $down = false;

            private function units(): array
            {
                $u = fn ($card, $serial, $customer) => ['card' => $card, 'order' => 0, 'item' => 'HWPL20417', 'name' => 'Telescope 30°', 'serial' => $serial, 'deliveryNo' => 1153,
                    'delivered' => '2026-12-01', 'installed' => false, 'customer' => $customer, 'directCustomer' => $customer];

                return [$u(33942, '1631422', 'C07554'), $u(33944, '1631424', 'C07554'), $u(33990, '1631490', 'C00100')];
            }

            public function search(string $serial): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }

                return array_values(array_filter($this->units(), fn ($u) => str_starts_with($u['serial'], $serial)));
            }

            public function forCustomer(string $cardCode): array
            {
                return array_values(array_filter($this->units(), fn ($u) => $u['customer'] === $cardCode));
            }
        };
        $this->app->instance(SapSerials::class, $this->sap);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function sale(User $by, array $extra = []): TestResponse
    {
        return $this->as($by)->post('/secondary-sales', ['hospital' => 'Ruban Memorial Hospital', 'city' => 'Patna', 'item_code' => 'HWPL20417', 'quantity' => 1,
            'value' => 96000, 'sold_on' => '2026-12-02', 'serial' => '1631422', ...$extra]);
    }

    public function test_a_dealer_passes_a_lead_to_the_cluster(): void
    {
        $this->as($this->dealer)->post('/dealer/leads', ['contact_name' => 'Dr. Sinha', 'mobile' => '98480 55555', 'specialty' => 'UROLOGY', 'hospital_name' => 'Sinha Clinic',
            'city' => 'Patna', 'pin' => '800013', 'product_interest' => 'BK_ULTRASOUND'])->assertSessionHasNoErrors();
        $lead = Lead::sole();
        $this->assertSame(['DEALER', 'C07554', $this->patna->id, 'NEW', null, $this->dealer->id], [$lead->source, $lead->referred_by_dealer, $lead->cluster_id, $lead->status->value, $lead->owner_id, $lead->created_by]);

        // the same contact again: refused without saying whose it is
        $this->as($this->otherDealer)->post('/dealer/leads', ['contact_name' => 'Dr. S', 'mobile' => '9848055555', 'hospital_name' => 'X', 'city' => 'Patna', 'product_interest' => 'BK_ULTRASOUND'])
            ->assertSessionHasErrors(['mobile' => 'Healthware already has this contact.']);
        $this->as($this->dealer)->post('/dealer/leads', ['contact_name' => 'Dr. T', 'hospital_name' => 'X', 'city' => 'Patna', 'product_interest' => 'NOPE'])->assertSessionHasErrors('product_interest');

        $this->as($this->dealer)->get('/dealer/leads')->assertInertia(fn (Assert $p) => $p->component('Dealer/Leads')->has('leads', 1)
            ->where('leads.0.status', 'With Healthware')->where('leads.0.owner', null));
        $this->as($this->otherDealer)->get('/dealer/leads')->assertInertia(fn (Assert $p) => $p->has('leads', 0));
        $this->as($this->rm)->get("/leads/{$lead->id}")->assertInertia(fn (Assert $p) => $p->where('lead.source', 'Dealer')->where('lead.referredBy', 'North East Meditech'));
        $this->as($this->rm)->get('/dealer/leads')->assertForbidden();   // the portal page is for dealers
    }

    public function test_secondary_sales_need_the_dealers_own_serial_and_healthware_verifies(): void
    {
        $this->sale($this->dealer, ['serial' => ''])->assertSessionHasErrors(['serial' => 'This item is serial-tracked: give its serial.']);
        $this->sale($this->dealer, ['serial' => '1631490'])->assertSessionHasErrors(['serial' => 'This serial was not delivered to you.']);
        $this->sale($this->dealer, ['serial' => '9999999'])->assertSessionHasErrors(['serial' => 'SAP has no unit with this serial. Check it.']);
        $this->sale($this->dealer, ['quantity' => 2])->assertSessionHasErrors(['quantity' => 'Report a serial-tracked item one unit, one serial, at a time.']);
        $this->sap->down = true;
        $this->sale($this->dealer)->assertSessionHasErrors(['serial' => 'SAP could not be read just now. Try again in a few minutes.']);
        $this->sap->down = false;
        $this->sale($this->dealer)->assertSessionHasNoErrors();
        $this->sale($this->dealer)->assertSessionHasErrors(['serial' => 'This serial has been reported already.']);
        $this->sale($this->dealer, ['item_code' => 'HWPL90001', 'quantity' => 10, 'value' => 80000, 'serial' => null])->assertSessionHasNoErrors();   // consumables
        $this->sale($this->rm)->assertForbidden();   // dealers report, Healthware verifies
        $this->assertSame(33942, SecondarySale::first()->sap_card);

        [$telescope, $baskets] = SecondarySale::orderBy('id')->get()->all();
        $this->as($this->rmWest)->post("/secondary-sales/{$telescope->id}/decide", ['action' => 'verify'])->assertNotFound();   // not their dealer
        $this->as($this->dealer)->post("/secondary-sales/{$telescope->id}/decide", ['action' => 'verify'])->assertForbidden();
        $this->as($this->rm)->post("/secondary-sales/{$baskets->id}/decide", ['action' => 'reject'])->assertSessionHasErrors(['remarks' => 'Say why, so the dealer can correct it.']);
        $this->as($this->rm)->post("/secondary-sales/{$baskets->id}/decide", ['action' => 'reject', 'remarks' => 'No invoice to the hospital attached'])->assertSessionHasNoErrors();
        $this->as($this->support)->post("/secondary-sales/{$telescope->id}/decide", ['action' => 'verify'])->assertSessionHasNoErrors();

        $this->as($this->dealer)->get('/secondary-sales')->assertInertia(fn (Assert $p) => $p->component('Dealer/SecondarySales')->where('isDealer', true)
            ->where('sales.0.statusLabel', 'Rejected')->where('sales.0.remarks', 'No invoice to the hospital attached')->where('sales.1.statusLabel', 'Verified'));
        $this->as($this->otherDealer)->get('/secondary-sales')->assertInertia(fn (Assert $p) => $p->has('sales', 0));

        // a rejected report frees the unit for a corrected one
        $this->sale($this->dealer, ['serial' => '1631424'])->assertSessionHasNoErrors();
        $third = SecondarySale::latest('id')->first();
        $this->as($this->rm)->post("/secondary-sales/{$third->id}/decide", ['action' => 'reject', 'remarks' => 'Wrong hospital'])->assertSessionHasNoErrors();
        $this->sale($this->dealer, ['serial' => '1631424', 'hospital' => 'Patna Medical College'])->assertSessionHasNoErrors();
    }

    public function test_service_requests_from_dealer_to_resolution(): void
    {
        $this->as($this->dealer)->get('/service-requests')->assertInertia(fn (Assert $p) => $p->component('Dealer/ServiceRequests')->has('units', 2)->where('units.0.label', '1631422 · Telescope 30°'));
        $this->as($this->dealer)->post('/service-requests', ['card' => 33990, 'hospital' => 'X', 'issue' => 'Blurred image'])->assertSessionHasErrors(['card' => 'Choose one of your units.']);
        $this->as($this->dealer)->post('/service-requests', ['hospital' => 'X', 'issue' => 'Blurred image'])->assertSessionHasErrors(['card' => 'Choose the unit, or the item if it has no serial.']);
        $this->as($this->dealer)->post('/service-requests', ['card' => 33942, 'hospital' => 'Ruban Memorial Hospital', 'issue' => 'Blurred image at the distal end'])->assertSessionHasNoErrors();
        $sr = ServiceRequest::sole();
        $this->assertSame(['1631422', 'HWPL20417', 'OPEN', '2026-12-06 10:00:00'], [$sr->serial, $sr->item_code, $sr->status, $sr->respond_by->toDateTimeString()]);

        $move = fn (User $by, string $to, array $extra = []) => $this->as($by)->post("/service-requests/{$sr->id}/move", ['to' => $to, ...$extra]);
        $move($this->dealer, 'CLOSED')->assertSessionHasErrors(['to' => 'This request cannot move from Open to Closed.']);
        $move($this->rmWest, 'IN_PROGRESS')->assertNotFound();
        $move($this->rm, 'IN_PROGRESS', ['engineer_id' => $this->otherDealer->id])->assertSessionHasErrors(['engineer_id' => 'Choose a Healthware person.']);
        $this->travel(4)->days();
        $this->as($this->rm)->get('/service-requests')->assertInertia(fn (Assert $p) => $p->where('requests.0.overdue', true));
        $move($this->rm, 'IN_PROGRESS', ['engineer_id' => $this->cae->id])->assertSessionHasNoErrors();
        $move($this->support, 'RESOLVED')->assertSessionHasErrors(['to' => 'Say what was done to resolve it.']);
        $move($this->support, 'RESOLVED', ['note' => 'Replaced the light guide'])->assertSessionHasNoErrors();
        $move($this->dealer, 'OPEN')->assertSessionHasErrors(['to' => 'Say what is still wrong.']);
        $move($this->dealer, 'CLOSED')->assertSessionHasNoErrors();

        $this->as($this->dealer)->get("/service-requests/{$sr->id}")->assertInertia(fn (Assert $p) => $p->component('Dealer/ServiceRequest')
            ->where('request.engineer', 'Ravi (CAE)')->where('request.statusLabel', 'Closed')->has('request.history', 4)->where('moves', [])
            ->where('request.history.1.engineer', 'Ravi (CAE)')->where('request.history.2.note', 'Replaced the light guide'));
        $this->as($this->otherDealer)->get("/service-requests/{$sr->id}")->assertNotFound();
        $this->as($this->rm)->post('/service-requests', ['card' => 33942, 'hospital' => 'X', 'issue' => 'Y'])->assertForbidden();
    }
}
