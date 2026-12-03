<?php

namespace Tests\Feature;

use App\Domain\Accounts\TaxIds;
use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\CustomerRequest;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\OrderRequest;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\SapAccountFinancials;
use App\Sap\SapCatalog;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Fakes\FakeSapCatalog;
use Tests\TestCase;

class OrdersTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $other;

    private User $finance;

    private Account $account;

    private Opportunity $opp;

    private QuoteVersion $pi;

    private FakeSapCatalog $sap;

    private SapAccountFinancials $fin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Queue::fake(); // the posting worker is tested on its own; here we check what gets queued
        Storage::fake('local');
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id, 'sap_slp_code' => 173]);
        $this->exec->clusters()->attach($hyd);
        $this->other = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id]);
        $this->finance = User::factory()->role(Role::Finance)->create();

        $this->account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise Hospital', 'classification' => 'CORPORATE', 'state' => 'TS',
            'address' => 'Road No. 1', 'area' => 'Banjara Hills', 'city' => 'Hyderabad', 'pin' => '500034', 'cluster_id' => $hyd->id, 'sap_card_code' => 'L13581']);
        $this->opp = app(Opportunities::class)->create($this->exec, [
            'title' => 'Logic 4K tower', 'account_id' => $this->account->id, 'contact_name' => 'Dr. X',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'direct',
            'expected_value' => 1000000, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Tower', 'quantity' => 1, 'unit_value' => 1000000]]);
        $this->opp->forceFill(['stage' => 'D'])->save();

        $this->pi = QuoteVersion::create(['opportunity_id' => $this->opp->id, 'quote_no' => 'QT-1042', 'version' => 3, 'category' => 'PI', 'status' => 'ISSUED',
            'total_net' => 1000000, 'issued_at' => now()->subDays(5), 'valid_until' => '2026-12-28']);
        $this->pi->lines()->create(['item_code' => 'HWPL20354', 'name' => 'Tower', 'quantity' => 1, 'mrp' => 900000, 'discount_percent' => 0, 'net_unit' => 900000, 'net_total' => 900000, 'sort' => 0]);
        $this->pi->lines()->create(['item_code' => 'HWPL20355', 'name' => 'Light source', 'quantity' => 1, 'mrp' => 120000, 'discount_percent' => 16.7, 'net_unit' => 100000, 'net_total' => 100000, 'below_msp_percent' => 2, 'sort' => 1]);
        $this->pi->approvals()->create(['step_role' => 'RM', 'action' => 'approve', 'by_user_id' => $rm->id]);

        $this->sap = new FakeSapCatalog;
        $this->sap->headers['L13581'] = ['type' => 'L', 'bill' => 'Sunrise Hospital', 'ship' => 'Sunrise Hospital'];
        $this->app->instance(SapCatalog::class, $this->sap);
        $this->fin = new class extends SapAccountFinancials
        {
            public array $invoices = [];

            public bool $down = false;

            public function openInvoices(string $cardCode): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }

                return $this->invoices;
            }
        };
        $this->app->instance(SapAccountFinancials::class, $this->fin);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function piPosted(): void
    {
        QueueItem::create(['uuid' => 'q-1', 'doc_type' => DocumentType::Quotation, 'operation' => 'create', 'record_type' => 'quote_version', 'record_id' => $this->pi->id,
            'record_version' => 1, 'payload' => [], 'status' => QueueStatus::Posted, 'sap_key' => '9123', 'sap_docnum' => 260412]);
    }

    private function po(array $extra = []): array
    {
        return ['quote_version_id' => $this->pi->id, 'po_number' => 'SMH/PUR/118', 'po_date' => '2026-11-28', 'po_value' => 1005000,
            'deliver_by' => '2026-12-20', 'po_file' => UploadedFile::fake()->create('po.pdf', 120, 'application/pdf'), ...$extra];
    }

    private function customer(array $extra = []): array
    {
        $first14 = '36AABCS1234F1Z';

        return ['gstin' => $first14.TaxIds::checkChar($first14), 'pan' => 'AABCS1234F', 'pay_terms_code' => 1,
            'bill_street' => 'Road No. 1', 'bill_city' => 'Hyderabad', 'bill_pin' => '500034', 'bill_state' => 'TS', 'ship_same' => true,
            'gst_file' => UploadedFile::fake()->create('gst.pdf', 50, 'application/pdf'), 'pan_file' => UploadedFile::fake()->create('pan.jpg', 50, 'image/jpeg'), ...$extra];
    }

    private function record(array $data): TestResponse
    {
        return $this->as($this->exec)->post("/opportunities/{$this->opp->id}/orders", $data);
    }

    private function orderJob(): ?QueueItem
    {
        return QueueItem::where('doc_type', DocumentType::SalesOrder->value)->first();
    }

    public function test_the_po_must_match_the_posted_proforma_invoice(): void
    {
        $this->as($this->exec)->get("/opportunities/{$this->opp->id}/order/new")->assertInertia(fn (Assert $p) => $p->component('Orders/Create')
            ->where('needsCustomer', true)->where('proformas.0.posted', false)->has('options.terms', 2));

        $this->record($this->po())->assertSessionHasErrors(['quote_version_id' => 'This Proforma Invoice has not reached SAP yet. See "Not yet posted".']);
        $this->piPosted();
        $this->record($this->po(['po_value' => 1020000]))->assertSessionHasErrors(['po_value' => 'The PO value differs from the Proforma Invoice by 2.0%; at most 1% is allowed. Revise the PI, or ask the customer to correct the PO.']);
        $this->record($this->po())->assertSessionHasErrors(['customer' => 'Sunrise Hospital is not a customer in SAP yet. Fill in the customer details for Finance.']);
        $this->as($this->other)->post("/opportunities/{$this->opp->id}/orders", $this->po())->assertNotFound();   // not theirs to see
        $this->as(User::factory()->role(Role::Admin)->create())->post("/opportunities/{$this->opp->id}/orders", [])->assertForbidden();
        $this->assertSame(0, OrderRequest::count());
    }

    public function test_customer_details_are_checked(): void
    {
        $this->piPosted();
        $this->record($this->po(['customer' => $this->customer(['gstin' => '36AABCS1234F1ZX'])]))->assertSessionHasErrors(['customer.gstin' => 'This GSTIN is not valid: check each character.']);
        $this->record($this->po(['customer' => $this->customer(['pan' => 'AABCT1234F'])]))->assertSessionHasErrors(['customer.pan' => 'The PAN must be the one inside the GSTIN (AABCS1234F).']);
        $this->record($this->po(['customer' => $this->customer(['bill_state' => 'KT'])]))->assertSessionHasErrors(['customer.bill_state' => 'The GSTIN is not from Karnataka.']);
        $this->record($this->po(['customer' => $this->customer(['gst_file' => null])]))->assertSessionHasErrors(['customer.gst_file' => 'Attach the GST registration certificate.']);
        $this->record($this->po(['customer' => $this->customer(['pay_terms_code' => 999])]))->assertSessionHasErrors('customer.pay_terms_code');
        $this->record($this->po(['customer' => $this->customer(['ship_same' => false])]))->assertSessionHasErrors(['customer.ship_street', 'customer.ship_pin']);
        $this->assertSame(0, OrderRequest::count());
    }

    public function test_a_new_customer_goes_through_finance_then_the_order_is_queued_after_the_conversion(): void
    {
        $this->piPosted();
        $this->record($this->po(['customer' => $this->customer()]))->assertSessionHasNoErrors();
        $r = OrderRequest::sole();
        $this->assertSame('CUSTOMER_PENDING', $r->status);
        $this->assertSame('ACCEPTED', $this->pi->fresh()->status);
        Storage::disk('local')->assertExists($r->po_file);
        $this->assertNull($this->orderJob());
        $this->as($this->exec)->get("/opportunities/{$this->opp->id}")->assertInertia(fn (Assert $p) => $p
            ->where('order.current.statusLabel', 'Waiting for customer creation')->where('order.canRecord', false));

        // Finance sees it waiting; others cannot decide
        $cr = CustomerRequest::sole();
        $this->as($this->finance)->get('/orders')->assertInertia(fn (Assert $p) => $p->where('isFinance', true)->has('customerRequests', 1)->where('customerRequests.0.order', $r->id));
        $this->as($this->exec)->post("/customer-requests/{$cr->id}/decide", ['action' => 'approve'])->assertForbidden();
        $this->as($this->finance)->post("/customer-requests/{$cr->id}/decide", ['action' => 'reject'])->assertSessionHasErrors(['remarks' => 'Say why, so the Sales Exec knows what to correct.']);
        $this->as($this->finance)->post("/customer-requests/{$cr->id}/decide", ['action' => 'reject', 'remarks' => 'PAN card unreadable'])->assertSessionHasNoErrors();

        // the Exec sends them again; Finance approves
        $this->as($this->exec)->get("/orders/{$r->id}")->assertInertia(fn (Assert $p) => $p->where('canResend', true)->where('customerRequests.0.remarks', 'PAN card unreadable'));
        $this->as($this->exec)->post("/orders/{$r->id}/customer", ['customer' => $this->customer()])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/orders/{$r->id}/customer", ['customer' => $this->customer()])->assertSessionHasErrors(['customer' => 'Finance has these customer details already.']);
        $cr = CustomerRequest::where('status', 'PENDING')->sole();
        $this->as($this->finance)->post("/customer-requests/{$cr->id}/decide", ['action' => 'approve'])->assertSessionHasNoErrors();

        $conversion = QueueItem::where('doc_type', DocumentType::BusinessPartner->value)->sole();
        $this->assertSame('update', $conversion->operation);
        $this->assertSame("BusinessPartners('L13581')", $conversion->payload['__path']);
        $this->assertSame('cCustomer', $conversion->payload['CardType']);
        $this->assertSame('Sunrise Hospital', $conversion->payload['BPAddresses'][0]['AddressName']);
        $this->assertSame('AABCS1234F', $this->account->fresh()->pan);

        $job = $this->orderJob();
        $this->assertSame($conversion->id, $job->depends_on, 'the order waits for the customer');
        $this->assertSame('QUEUED', $r->fresh()->status);
        $this->assertSame(['BaseType' => 23, 'BaseEntry' => 9123, 'BaseLine' => 1, 'U_APPROVALID' => (string) $this->pi->approvals()->value('id')], $job->payload['DocumentLines'][1]);
        $this->assertSame('SMH/PUR/118', $job->payload['NumAtCard']);
        $this->assertSame(173, $job->payload['SalesPersonCode']);

        // stage F once SAP returns the order number
        $facts = app(Opportunities::class)->facts($this->opp->fresh());
        $this->assertTrue($facts['customerPo']);
        $this->assertFalse($facts['sapOrder']);
        $job->update(['status' => QueueStatus::Posted, 'sap_key' => '5521', 'sap_docnum' => 250331]);
        $this->assertTrue(app(Opportunities::class)->facts($this->opp->fresh())['sapOrder']);
        $this->as($this->exec)->get("/orders/{$r->id}")->assertInertia(fn (Assert $p) => $p->where('order.statusLabel', 'Ordered')->where('order.orderNumber', 250331));
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/move", ['stage' => 'F'])->assertSessionHasNoErrors();
        $this->assertSame('F', $this->opp->fresh()->stage->value);
    }

    public function test_an_existing_customer_is_credit_checked(): void
    {
        $this->piPosted();
        $this->sap->headers['L13581']['type'] = 'C';
        $this->fin->invoices = [
            ['docNum' => 240562, 'date' => '2026-07-01', 'due' => '2026-08-01', 'ref' => null, 'total' => 324000.0, 'balance' => 124000.0],
            ['docNum' => 240990, 'date' => '2026-11-20', 'due' => '2026-12-20', 'ref' => null, 'total' => 50000.0, 'balance' => 50000.0],
        ];

        $this->fin->down = true;
        $this->record($this->po())->assertSessionHasErrors(['po_number' => 'SAP could not be read just now. Try again in a few minutes.']);
        $this->fin->down = false;

        $this->record($this->po())->assertSessionHasNoErrors();
        $r = OrderRequest::sole();
        $this->assertSame('CREDIT_HOLD', $r->status);
        $this->assertSame([['docNum' => 240562, 'days' => 124, 'balance' => 124000]], $r->overdue);
        $this->assertNull($this->orderJob());
        $this->record($this->po())->assertSessionHasErrors(['po_number' => 'This opportunity has a customer PO already.']);

        $this->as($this->finance)->post("/orders/{$r->id}/hold", ['action' => 'release'])->assertSessionHasErrors(['remarks' => 'Remarks are needed: they stay on the order.']);
        $this->as($this->exec)->post("/orders/{$r->id}/hold", ['action' => 'release', 'remarks' => 'x'])->assertForbidden();
        $this->as($this->finance)->post("/orders/{$r->id}/hold", ['action' => 'release', 'remarks' => 'Cheque received'])->assertSessionHasNoErrors();
        $this->assertSame('QUEUED', $r->fresh()->status);
        $this->assertNull($this->orderJob()->depends_on);
        $this->as($this->finance)->post("/orders/{$r->id}/hold", ['action' => 'reject', 'remarks' => 'x'])->assertSessionHasErrors(['remarks' => 'This order is not on credit hold.']);
    }

    public function test_finance_rejects_a_held_order_and_a_clean_customer_is_queued_at_once(): void
    {
        $this->piPosted();
        $this->sap->headers['L13581']['type'] = 'C';
        $this->fin->invoices = [['docNum' => 1, 'date' => '2026-01-01', 'due' => '2026-02-01', 'ref' => null, 'total' => 10.0, 'balance' => 10.0]];
        $this->record($this->po())->assertSessionHasNoErrors();
        $r = OrderRequest::sole();
        $this->as($this->finance)->post("/orders/{$r->id}/hold", ['action' => 'reject', 'remarks' => 'Clear the dues first'])->assertSessionHasNoErrors();
        $this->assertSame('REJECTED', $r->fresh()->status);
        $this->assertFalse(app(Opportunities::class)->facts($this->opp->fresh())['customerPo'], 'a rejected PO does not count');

        // a new PO, dues cleared
        $this->fin->invoices = [];
        $this->record($this->po(['po_number' => 'SMH/PUR/119']))->assertSessionHasNoErrors();
        $this->assertSame('QUEUED', OrderRequest::latest('id')->first()->status);
        $this->assertNotNull($this->orderJob());
        $this->as($this->exec)->get('/orders')->assertInertia(fn (Assert $p) => $p->has('orders', 2)->where('orders.0.statusLabel', 'Not yet posted'));
        $this->as($this->other)->get("/orders/{$r->id}")->assertNotFound();
    }
}
