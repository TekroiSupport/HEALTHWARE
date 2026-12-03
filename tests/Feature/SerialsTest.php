<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\DealerOrder;
use App\Models\DealerOrderLink;
use App\Models\EndUserPo;
use App\Models\Installation;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\OrderRequest;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\SerialAllocation;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\SapSerials;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class SerialsTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $nsm;

    private User $other;

    private DealerOrder $order;

    private EndUserPo $poA;

    private EndUserPo $poB;

    private OrderRequest $direct;

    private SapSerials $sap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Queue::fake();
        Storage::fake('local');
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $east = Region::create(['name' => 'East']);
        $patna = Cluster::create(['region_id' => $east->id, 'name' => 'Patna']);
        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $rm->regions()->attach($east);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id]);
        $this->exec->clusters()->attach($patna);
        $this->other = User::factory()->role(Role::Exec)->create(['manager_id' => User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id])->id]);

        $ruban = Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruban Memorial Hospital', 'classification' => 'CORPORATE', 'state' => 'BR',
            'address' => 'Patliputra Colony', 'city' => 'Patna', 'cluster_id' => $patna->id, 'sap_card_code' => 'C06120']);
        $opp = app(Opportunities::class)->create($this->exec, [
            'title' => 'Urology set via dealer', 'account_id' => $ruban->id, 'contact_name' => 'Dr. Sinha',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'dealer',
            'expected_value' => 300000, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Telescopes', 'quantity' => 3, 'unit_value' => 100000]]);

        // a dealer order whose sales order (DocEntry 37342) is in SAP, serving two end-user POs
        $this->order = DealerOrder::create(['dealer_card_code' => 'C07554', 'dealer_name' => 'North East Meditech', 'owner_id' => $this->exec->id, 'opportunity_id' => $opp->id,
            'po_number' => 'NEM/HW/77', 'po_date' => '2026-11-20', 'deliver_by' => '2026-12-10', 'po_file' => 'x', 'po_file_name' => 'po.pdf', 'status' => 'QUEUED', 'approver_role' => 'RM', 'total' => 255000,
            'queue_item_id' => $this->postedOrderJob('dealer_order', 1, 37342, 251002)->id]);
        $line = $this->order->lines()->create(['item_code' => 'HWPL20417', 'name' => 'Telescope 30°', 'quantity' => 3, 'mrp' => 100000, 'unit_price' => 85000, 'end_user_price' => 95000]);
        $this->poA = $this->endUserPo($ruban, 'RMH/PUR/12', 2, 95000, $opp);
        $this->poB = $this->endUserPo(null, 'SC/88', 1, 97000);
        DealerOrderLink::create(['dealer_order_line_id' => $line->id, 'end_user_po_line_id' => $this->poA->lines()->sole()->id, 'quantity' => 2]);
        DealerOrderLink::create(['dealer_order_line_id' => $line->id, 'end_user_po_line_id' => $this->poB->lines()->sole()->id, 'quantity' => 1]);

        // a direct order (DocEntry 37400)
        $pi = QuoteVersion::create(['opportunity_id' => $opp->id, 'quote_no' => 'QT-1042', 'version' => 3, 'category' => 'PI', 'status' => 'ACCEPTED', 'total_net' => 90000]);
        $pi->lines()->create(['item_code' => 'HWPL08939', 'name' => 'Camera head', 'quantity' => 1, 'mrp' => 100000, 'discount_percent' => 10, 'net_unit' => 90000, 'net_total' => 90000, 'sort' => 0]);
        $this->direct = OrderRequest::create(['opportunity_id' => $opp->id, 'quote_version_id' => $pi->id, 'account_id' => $ruban->id, 'po_number' => 'RMH/DIR/5', 'po_date' => '2026-11-25',
            'po_value' => 90000, 'deliver_by' => '2026-12-10', 'po_file' => 'x', 'po_file_name' => 'po.pdf', 'status' => 'QUEUED', 'created_by' => $this->exec->id,
            'queue_item_id' => $this->postedOrderJob('order_request', 1, 37400, 251050)->id]);

        // SAP's equipment cards, as created on delivery 1153 and 1160
        $this->sap = new class extends SapSerials
        {
            public bool $down = false;

            /** @var list<array<string, mixed>> */
            public array $units = [
                ['card' => 33942, 'order' => 37342, 'item' => 'HWPL20417', 'name' => 'Telescope 30°', 'serial' => '1631422', 'deliveryNo' => 1153, 'delivered' => '2026-12-01', 'installed' => false, 'customer' => 'C07554', 'directCustomer' => 'C07554'],
                ['card' => 33943, 'order' => 37342, 'item' => 'HWPL20417', 'name' => 'Telescope 30°', 'serial' => '1---', 'deliveryNo' => 1153, 'delivered' => '2026-12-01', 'installed' => false, 'customer' => 'C07554', 'directCustomer' => 'C07554'],
                ['card' => 33944, 'order' => 37342, 'item' => 'HWPL20417', 'name' => 'Telescope 30°', 'serial' => '1631424', 'deliveryNo' => 1153, 'delivered' => '2026-12-01', 'installed' => false, 'customer' => 'C07554', 'directCustomer' => 'C07554'],
                ['card' => 33960, 'order' => 37400, 'item' => 'HWPL08939', 'name' => 'Camera head', 'serial' => '1101197602', 'deliveryNo' => 1160, 'delivered' => '2026-12-02', 'installed' => false, 'customer' => 'C06120', 'directCustomer' => 'C06120'],
            ];

            public function forOrders(array $orderEntries): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }

                return array_values(array_filter($this->units, fn ($u) => in_array($u['order'], $orderEntries, true)));
            }

            public function search(string $serial): array
            {
                return array_values(array_filter([...$this->units,
                    ['card' => 20001, 'order' => 0, 'item' => 'HWPL11111', 'name' => 'Old unit', 'serial' => '1631999', 'deliveryNo' => 400, 'delivered' => '2023-05-01', 'installed' => true, 'customer' => 'C00087', 'directCustomer' => 'C00087']],
                    fn ($u) => str_starts_with($u['serial'], $serial)));
            }
        };
        $this->app->instance(SapSerials::class, $this->sap);
    }

    private function postedOrderJob(string $recordType, int $recordId, int $docEntry, int $docNum): QueueItem
    {
        return QueueItem::create(['uuid' => (string) Str::uuid(), 'doc_type' => DocumentType::SalesOrder, 'operation' => 'create', 'record_type' => $recordType, 'record_id' => $recordId,
            'record_version' => 1, 'payload' => [], 'status' => QueueStatus::Posted, 'sap_key' => (string) $docEntry, 'sap_docnum' => $docNum]);
    }

    private function endUserPo(?Account $account, string $number, int $qty, int $price, ?Opportunity $opp = null): EndUserPo
    {
        $po = EndUserPo::create(['dealer_card_code' => 'C07554', 'dealer_name' => 'North East Meditech', 'account_id' => $account?->id, 'end_user' => 'Dr. X',
            'organisation' => $account?->name ?? 'Sinha Clinic', 'opportunity_id' => $opp?->id, 'po_number' => $number, 'po_date' => '2026-11-18', 'po_file' => 'x', 'po_file_name' => 'eupo.pdf', 'owner_id' => $this->exec->id]);
        $po->lines()->create(['item_code' => 'HWPL20417', 'name' => 'Telescope 30°', 'quantity' => $qty, 'unit_price' => $price]);

        return $po;
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function give(int $card, EndUserPo $po): TestResponse
    {
        return $this->as($this->exec)->post("/dealer-orders/{$this->order->id}/serials/{$card}/allocate", ['end_user_po_line_id' => $po->lines()->sole()->id]);
    }

    private function installDealer(int $card, array $extra = []): TestResponse
    {
        return $this->as($this->exec)->post("/dealer-orders/{$this->order->id}/serials/{$card}/install", [
            'installed_on' => '2026-12-03', 'location' => 'Urology OT 2, Ruban Memorial Hospital', 'report' => UploadedFile::fake()->create('ir.pdf', 60, 'application/pdf'), ...$extra]);
    }

    public function test_serials_go_to_end_users_up_to_the_linked_quantity(): void
    {
        $this->as($this->exec)->get("/dealer-orders/{$this->order->id}")->assertInertia(fn (Assert $p) => $p
            ->where('serials.ready', true)->has('serials.units', 3)->where('serials.units.1.placeholder', true)->has('serials.endUserLines', 2));

        $this->give(33942, $this->poB)->assertSessionHasNoErrors();
        $this->give(33944, $this->poB)->assertSessionHasErrors(['end_user_po_line_id' => 'All 1 linked to this end-user PO have serials.']);
        $this->give(33942, $this->poA)->assertSessionHasErrors(['end_user_po_line_id' => 'This serial is allocated already.']);
        $this->give(33944, $this->poA)->assertSessionHasNoErrors();
        $this->give(33960, $this->poA)->assertSessionHasErrors(['end_user_po_line_id' => 'This unit was not delivered on this order.']);
        $this->as($this->other)->post("/dealer-orders/{$this->order->id}/serials/33943/allocate", ['end_user_po_line_id' => $this->poA->lines()->sole()->id])->assertNotFound();
        $this->as(User::factory()->role(Role::Admin)->create())->post("/dealer-orders/{$this->order->id}/serials/33943/allocate", [])->assertForbidden();
        $this->assertSame(2, SerialAllocation::count());

        $this->sap->down = true;
        $this->give(33943, $this->poA)->assertSessionHasErrors(['end_user_po_line_id' => 'SAP could not be read just now. Try again in a few minutes.']);
        $this->as($this->exec)->get("/dealer-orders/{$this->order->id}")->assertInertia(fn (Assert $p) => $p->where('serials.sapError', 'SAP could not be read just now: serials are not shown.'));
    }

    public function test_an_installation_updates_the_equipment_card_with_the_end_user(): void
    {
        $this->installDealer(33944)->assertSessionHasErrors(['installed_on' => 'Give the serial to its end user first.']);
        $this->give(33944, $this->poA)->assertSessionHasNoErrors();
        $this->installDealer(33944, ['installed_on' => '2026-11-30'])->assertSessionHasErrors(['installed_on' => 'The installation date is before the delivery (01 Dec 2026).']);
        $this->installDealer(33944, ['installed_on' => '2026-12-04'])->assertSessionHasErrors(['installed_on' => 'The installation date cannot be in the future.']);
        $this->installDealer(33944)->assertSessionHasNoErrors();
        $this->installDealer(33944)->assertSessionHasErrors(['installed_on' => 'This unit is recorded as installed already.']);

        $i = Installation::sole();
        Storage::disk('local')->assertExists($i->report_file);
        $job = QueueItem::where('doc_type', DocumentType::EquipmentCard->value)->sole();
        $this->assertSame(['update', 'installation', 'CustomerEquipmentCards(33944)'], [$job->operation, $job->record_type, $job->payload['__path']]);
        $this->assertSame('Y', $job->payload['U_INSTAL']);
        $this->assertSame('C06120', $job->payload['DirectCustomerCode'], 'the end user, not the dealer');
        $this->assertSame('IR-00001 · installed 03.12.2026', $job->payload['U_INSTREPORT']);

        // installed: the end user stays
        $this->as($this->exec)->delete('/serial-allocations/'.SerialAllocation::where('sap_card', 33944)->value('id'))->assertSessionHasErrors(['end_user_po_line_id' => 'The unit is installed: its end user stays.']);
        $this->as($this->other)->get("/installations/{$i->id}/report")->assertNotFound();
        $this->as($this->exec)->get("/installations/{$i->id}/report")->assertOk();

        // a direct sale: the buyer is the end user
        $this->as($this->exec)->post("/orders/{$this->direct->id}/serials/33960/install", ['installed_on' => '2026-12-02', 'location' => 'Ruban OT 1', 'report' => UploadedFile::fake()->create('ir2.pdf', 60, 'application/pdf')])
            ->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('DirectCustomerCode', QueueItem::where('doc_type', DocumentType::EquipmentCard->value)->latest('id')->first()->payload);
        $this->as($this->exec)->get("/orders/{$this->direct->id}")->assertInertia(fn (Assert $p) => $p->where('serials.units.0.installation.ref', 'IR-00002'));
    }

    public function test_trace_search_shows_the_whole_chain_with_both_prices(): void
    {
        $this->give(33942, $this->poB);
        $this->give(33944, $this->poA);
        $this->installDealer(33944);

        $chain = fn (TestResponse $r) => $r->assertInertia(fn (Assert $p) => $p->component('Serials/Index')
            ->has('chains', 1)->where('chains.0.kind', 'dealer')->where('chains.0.dealerPo', 'NEM/HW/77')->where('chains.0.order.number', 251002)
            ->where('chains.0.opportunity.title', 'Urology set via dealer')->has('chains.0.endUserPos', 2)->has('chains.0.units', 3));

        foreach (['1631424', 'NEM/HW', 'North East', 'Sinha Clinic', 'SC/88', 'DO-00001', '251002', 'IR-00001', 'HWPL20417'] as $q) {
            $chain($this->as($this->exec)->get('/serials?q='.urlencode($q)));
        }
        $this->as($this->exec)->get('/serials?q=1631424')->assertInertia(fn (Assert $p) => $p
            ->where('chains.0.units.2.serial', '1631424')->where('chains.0.units.2.endUser', 'Ruban Memorial Hospital')
            ->where('chains.0.units.2.dealerPrice', 85000)->where('chains.0.units.2.endUserPrice', 95000)->where('chains.0.units.2.installation.ref', 'IR-00001')
            ->where('chains.0.units.0.endUserPrice', 97000));

        // the direct order
        $this->as($this->exec)->get('/serials?q=1101197602')->assertInertia(fn (Assert $p) => $p->has('chains', 1)->where('chains.0.kind', 'direct')
            ->where('chains.0.quotation.label', 'QT-1042 v3')->where('chains.0.units.0.endUserPrice', 90000));

        // outside one's scope: nothing; a serial on no CRM order: national roles only
        $this->as($this->other)->get('/serials?q=NEM/HW')->assertInertia(fn (Assert $p) => $p->has('chains', 0));
        $this->as($this->exec)->get('/serials?q=1631999')->assertInertia(fn (Assert $p) => $p->has('chains', 0));
        $this->as($this->nsm)->get('/serials?q=1631999')->assertInertia(fn (Assert $p) => $p->has('chains', 1)->where('chains.0.kind', 'sap'));
        $this->as($this->exec)->get('/serials?q=x')->assertInertia(fn (Assert $p) => $p->has('chains', 0));
    }
}
