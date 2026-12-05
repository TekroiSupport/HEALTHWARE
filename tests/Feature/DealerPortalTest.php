<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\DealerOrder;
use App\Models\EndUserPo;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\Region;
use App\Models\SapItem;
use App\Models\SapPartner;
use App\Models\SerialAllocation;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\SapAccountFinancials;
use App\Sap\SapCatalog;
use App\Sap\SapSerials;
use App\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeSapCatalog;
use Tests\Fakes\RecordingSms;
use Tests\TestCase;

class DealerPortalTest extends TestCase
{
    use RefreshDatabase;

    private User $dealer;

    private User $otherDealer;

    private User $rm;

    private User $exec;

    private FakeSapCatalog $sap;

    private SapAccountFinancials $fin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Queue::fake();
        Storage::fake('local');

        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id]);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        SapPartner::create(['card_code' => 'C07554', 'name' => 'North East Meditech', 'card_type' => 'C', 'group_code' => 104, 'state' => 'BR', 'city' => 'Patna']);
        SapPartner::create(['card_code' => 'C00100', 'name' => 'Western Surgicals', 'card_type' => 'C', 'group_code' => 104, 'state' => 'MH']);
        $this->dealer = User::factory()->role(Role::Dealer)->create(['manager_id' => $this->rm->id, 'dealer_card_code' => 'C07554', 'name' => 'NEM desk']);
        $this->otherDealer = User::factory()->role(Role::Dealer)->create(['manager_id' => $rmWest->id, 'dealer_card_code' => 'C00100']);

        SapItem::create(['item_code' => 'HWPL20417', 'name' => 'Telescope 30°', 'mrp' => 100000, 'msp' => null, 'cost' => 41000, 'gst_rate' => 18, 'principal_code' => 'RW']);
        SapItem::create(['item_code' => 'HWPL20418', 'name' => 'Telescope 70°', 'mrp' => 110000, 'msp' => null, 'gst_rate' => 18, 'principal_code' => 'RW']);

        // NEM is on the dealer list; Western on HWPL's buying price, which must never show
        $this->sap = new FakeSapCatalog;
        $this->sap->partnerLists = ['C07554' => ['number' => 10, 'name' => 'RW Dealer PL'], 'C00100' => ['number' => 1, 'name' => 'GI Equipment Buying Price']];
        $this->sap->prices = ['HWPL20417' => [10 => 82000.0, 1 => 41000.0], 'HWPL20418' => [1 => 45000.0]];
        $this->app->instance(SapCatalog::class, $this->sap);
        $this->fin = new class extends SapAccountFinancials
        {
            public function openInvoices(string $cardCode): array
            {
                return [['docNum' => 240562, 'date' => '2026-07-01', 'due' => '2026-08-01', 'ref' => null, 'total' => 50000.0, 'balance' => 20000.0]];
            }
        };
        $this->app->instance(SapAccountFinancials::class, $this->fin);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function order(User $by, array $lines, array $extra = []): TestResponse
    {
        return $this->as($by)->post('/dealer-orders', ['po_number' => 'NEM/HW/90', 'po_date' => '2026-12-02', 'deliver_by' => '2026-12-20',
            'po_file' => UploadedFile::fake()->create('po.pdf', 40, 'application/pdf'), 'lines' => $lines, ...$extra]);
    }

    public function test_a_dealer_signs_in_with_a_code_to_its_mobile(): void
    {
        $sms = new RecordingSms;
        $this->app->instance(SmsSender::class, $sms);
        $this->dealer->update(['mobile' => '+919848012399']);

        $this->get('/dealer/login')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/DealerLogin'));
        $this->post('/dealer/login', ['mobile' => '9848012300'])->assertSessionHasErrors(['mobile' => 'This mobile is not registered for the dealer portal. Ask your Healthware contact.']);
        $this->post('/dealer/login', ['mobile' => $this->exec->mobile])->assertSessionHasErrors('mobile');   // staff use the staff page
        $this->assertSame([], $sms->sent);

        $this->post('/dealer/login', ['mobile' => '98480 12399'])->assertRedirect('/verify');
        $this->assertSame('+919848012399', $sms->sent[0]['to']);
        $this->post('/verify', ['code' => $sms->lastCode()])->assertRedirect('/');
        $this->get('/')->assertRedirect('/dealer');
        $this->post('/logout')->assertRedirect('/dealer/login');
    }

    public function test_a_dealer_stays_in_the_portal(): void
    {
        $this->as($this->dealer)->get('/')->assertRedirect('/dealer');
        foreach (['/leads', '/accounts', '/opportunities', '/orders', '/targets', '/forecast', '/approvals', '/events', '/demos', '/activities', '/not-yet-posted'] as $url) {
            $this->as($this->dealer)->get($url)->assertForbidden();
        }
        $this->as($this->dealer)->get('/dealer')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Dealer/Home')
            ->where('nav.0.href', '/dealer')->where('nav.1.href', '/dealer/prices')->where('nav.2.href', '/dealer/orders')->where('nav.4.href', '/serials')
            ->where('dealer.name', 'North East Meditech')->where('account.ageing.overdue', 20000)->where('priceList', 'RW Dealer PL'));
        $this->as($this->dealer)->get('/coming-soon/secondary-sales')->assertOk();
        $this->as($this->exec)->get('/dealer')->assertForbidden();   // the portal is for dealers
        $this->as(User::factory()->role(Role::Dealer)->create(['manager_id' => $this->rm->id]))->get('/dealer')->assertForbidden();   // no dealer code
    }

    public function test_prices_come_only_from_a_dealer_price_list(): void
    {
        $this->as($this->dealer)->get('/dealer/prices')->assertInertia(fn (Assert $p) => $p->component('Dealer/Prices')
            ->where('priceList', 'RW Dealer PL')->where('items.0.price', 82000)->where('items.1.price', null)
            ->missing('items.0.msp')->missing('items.0.cost'));

        // a dealer on HWPL's buying price list sees no price at all
        $this->as($this->otherDealer)->get('/dealer/prices')->assertInertia(fn (Assert $p) => $p->where('priceList', null)
            ->where('items.0.price', null)->where('items.1.price', null));
        $this->as($this->otherDealer)->getJson('/dealer-orders/items?q=Telescope')->assertJsonPath('0.dealerPrice', null)->assertJsonPath('0.msp', null);
        $this->order($this->otherDealer, [['item_code' => 'HWPL20417', 'quantity' => 1]])
            ->assertSessionHasErrors(['lines.0.item_code' => 'Healthware has not set your price for this item. Ask your Healthware contact.']);
    }

    public function test_a_dealer_orders_at_its_own_price_and_its_rm_approves(): void
    {
        $this->order($this->dealer, [['item_code' => 'HWPL20418', 'quantity' => 1]])->assertSessionHasErrors('lines.0.item_code');
        // the dealer and the price in the form are ignored: its own code, its SAP price
        $this->order($this->dealer, [['item_code' => 'HWPL20417', 'quantity' => 2, 'unit_price' => 1, 'end_user_price' => 95000]], ['dealer_card_code' => 'C00100', 'opportunity_id' => 999])
            ->assertSessionHasNoErrors();
        $o = DealerOrder::sole();
        $this->assertSame(['C07554', null, 82000.0, Role::Rm, $this->dealer->id], [$o->dealer_card_code, $o->opportunity_id, (float) $o->lines()->sole()->unit_price, $o->approver_role, $o->owner_id]);

        $this->as($this->otherDealer)->get("/dealer-orders/{$o->id}")->assertNotFound();
        $this->as($this->dealer)->post("/dealer-orders/{$o->id}/decide", ['action' => 'approve'])->assertForbidden();
        $this->as($this->rm)->get('/dealer-orders')->assertInertia(fn (Assert $p) => $p->has('waiting', 1));

        // the dealer sees the hold on its own account, so it can clear the dues
        $this->as($this->rm)->post("/dealer-orders/{$o->id}/decide", ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('CREDIT_HOLD', $o->fresh()->status);
        $this->as($this->dealer)->get('/dealer')->assertInertia(fn (Assert $p) => $p->where('recent.0.status', 'On credit hold')->where('counts.2.label', 'On credit hold')->where('counts.2.value', 1));
        $this->as($this->dealer)->get('/dealer/orders')->assertInertia(fn (Assert $p) => $p->component('DealerOrders/Index')->where('portal', true)->has('orders', 1)->has('waiting', 0));
    }

    public function test_a_dealer_records_end_user_pos_and_gives_serials_but_does_not_install(): void
    {
        $this->order($this->dealer, [['item_code' => 'HWPL20417', 'quantity' => 2]])->assertSessionHasNoErrors();
        $o = DealerOrder::sole();
        $this->as($this->dealer)->post('/end-user-pos', ['dealer_card_code' => 'C00100', 'end_user' => 'Dr. Sinha', 'organisation' => 'Sinha Clinic', 'po_number' => 'SC/88', 'po_date' => '2026-12-01',
            'po_file' => UploadedFile::fake()->create('eu.pdf', 40, 'application/pdf'), 'lines' => [['item_code' => 'HWPL20417', 'quantity' => 1, 'unit_price' => 96000]]])->assertSessionHasNoErrors();
        $po = EndUserPo::sole();
        $this->assertSame('C07554', $po->dealer_card_code);
        $this->as($this->dealer)->post("/end-user-pos/{$po->id}/lines/{$po->lines()->sole()->id}/link", ['order_line_id' => $o->lines()->sole()->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->as($this->otherDealer)->get("/end-user-pos/{$po->id}")->assertNotFound();

        // the sales order is in SAP and a unit delivered
        $job = QueueItem::create(['uuid' => 'so-1', 'doc_type' => DocumentType::SalesOrder, 'operation' => 'create', 'record_type' => 'dealer_order', 'record_id' => $o->id,
            'record_version' => 1, 'payload' => [], 'status' => QueueStatus::Posted, 'sap_key' => '37500', 'sap_docnum' => 251100]);
        // the order also serves a Healthware opportunity, which the dealer must not see
        $region = Region::create(['name' => 'East']);
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sinha Clinic', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Patna',
            'cluster_id' => Cluster::create(['region_id' => $region->id, 'name' => 'Patna'])->id]);
        Principal::seedDefaults();
        $opp = Opportunity::forceCreate(['company' => 'HWPL', 'title' => 'Internal deal name', 'account_id' => $account->id, 'principal_id' => Principal::value('id'),
            'channel' => 'dealer', 'stage' => 'D', 'expected_value' => 1, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        $o->update(['status' => 'QUEUED', 'queue_item_id' => $job->id, 'opportunity_id' => $opp->id]);
        $this->app->instance(SapSerials::class, new class extends SapSerials
        {
            public function forOrders(array $orderEntries): array
            {
                return $this->units();
            }

            public function search(string $serial): array
            {
                return array_values(array_filter($this->units(), fn ($u) => str_starts_with($u['serial'], $serial)));
            }

            private function units(): array
            {
                return [['card' => 34001, 'order' => 37500, 'item' => 'HWPL20417', 'name' => 'Telescope 30°', 'serial' => '1631500', 'deliveryNo' => 1170, 'delivered' => '2026-12-02', 'installed' => false, 'customer' => 'C07554', 'directCustomer' => 'C07554']];
            }
        });
        $this->as($this->dealer)->get("/dealer-orders/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('serials.canWork', true)->where('serials.canInstall', false)->where('order.opportunity', null)
            // MSP never reaches a dealer, not even as "below MSP"
            ->where('order.lines', fn ($l) => collect($l)->every(fn ($x) => $x['msp'] === null && $x['belowMsp'] === false)));
        $this->as($this->rm)->get("/dealer-orders/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('order.opportunity.title', 'Internal deal name'));
        $this->as($this->dealer)->post("/dealer-orders/{$o->id}/serials/34001/allocate", ['end_user_po_line_id' => $po->lines()->sole()->id])->assertSessionHasNoErrors();
        $this->assertSame(1, SerialAllocation::count());
        $this->as($this->dealer)->post("/dealer-orders/{$o->id}/serials/34001/install", ['installed_on' => '2026-12-03', 'location' => 'x', 'report' => UploadedFile::fake()->create('ir.pdf', 10)])->assertForbidden();
        $this->as($this->dealer)->get('/serials?q=1631500')->assertInertia(fn (Assert $p) => $p->has('chains', 1)->where('chains.0.opportunity', null)->where('chains.0.quotation', null)->where('chains.0.units.0.endUser', 'Sinha Clinic'));
        $this->as($this->rm)->get('/serials?q=1631500')->assertInertia(fn (Assert $p) => $p->where('chains.0.opportunity.title', 'Internal deal name'));
    }
}
