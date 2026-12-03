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
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\Region;
use App\Models\SapItem;
use App\Models\SapPartner;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\SapAccountFinancials;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class DealerOrdersTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $rmWest;

    private User $exec;

    private User $finance;

    private Opportunity $opp;

    private SapAccountFinancials $fin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Queue::fake(); // the posting worker is tested on its own; here we check what gets queued
        Storage::fake('local');
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $east = Region::create(['name' => 'East']);
        $patna = Cluster::create(['region_id' => $east->id, 'name' => 'Patna']);
        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rm->regions()->attach($east);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'sap_slp_code' => 173]);
        $this->exec->clusters()->attach($patna);
        $this->rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->finance = User::factory()->role(Role::Finance)->create();

        SapPartner::create(['card_code' => 'C07554', 'name' => 'North East Meditech', 'card_type' => 'C', 'group_code' => 104, 'state' => 'BR', 'city' => 'Patna']);
        SapPartner::create(['card_code' => 'C00100', 'name' => 'Another Dealer', 'card_type' => 'C', 'group_code' => 104, 'state' => 'WB']);
        SapPartner::create(['card_code' => 'C00087', 'name' => 'A hospital', 'card_type' => 'C', 'group_code' => 106]);
        SapItem::create(['item_code' => 'HWPL20354', 'name' => 'Telescope 30°', 'mrp' => 100000, 'msp' => 82000, 'gst_rate' => 18, 'principal_code' => 'RW']);
        SapItem::create(['item_code' => 'HWPL20355', 'name' => 'Light cable', 'mrp' => 20000, 'msp' => null, 'gst_rate' => 5, 'principal_code' => 'RW']);
        SapItem::create(['item_code' => 'HWPL30001', 'name' => 'No rate yet', 'mrp' => 5000, 'msp' => null, 'gst_rate' => null, 'principal_code' => 'RW']);

        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruban Memorial Hospital', 'classification' => 'CORPORATE', 'state' => 'BR',
            'address' => 'Patliputra Colony', 'city' => 'Patna', 'cluster_id' => $patna->id, 'sap_card_code' => 'C06120']);
        $this->opp = app(Opportunities::class)->create($this->exec, [
            'title' => 'Urology set via dealer', 'account_id' => $account->id, 'contact_name' => 'Dr. Sinha',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'dealer',
            'expected_value' => 300000, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Telescopes', 'quantity' => 3, 'unit_value' => 100000]]);
        $this->opp->forceFill(['stage' => 'D'])->save();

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

    private function order(User $by, array $lines, array $extra = []): TestResponse
    {
        return $this->as($by)->post('/dealer-orders', [
            'dealer_card_code' => 'C07554', 'opportunity_id' => $this->opp->id, 'po_number' => 'NEM/HW/77', 'po_date' => '2026-11-30', 'deliver_by' => '2026-12-15',
            'po_file' => UploadedFile::fake()->create('dealer-po.pdf', 80, 'application/pdf'), 'lines' => $lines, ...$extra,
        ]);
    }

    private function endUserPo(array $lines, array $extra = []): TestResponse
    {
        return $this->as($this->exec)->post('/end-user-pos', [
            'dealer_card_code' => 'C07554', 'opportunity_id' => $this->opp->id, 'end_user' => 'Dr. Sinha', 'organisation' => 'Ruban Memorial Hospital',
            'po_number' => 'RMH/PUR/12', 'po_date' => '2026-11-28', 'po_file' => UploadedFile::fake()->create('eupo.pdf', 50, 'application/pdf'), 'lines' => $lines, ...$extra,
        ]);
    }

    public function test_an_order_is_raised_checked_and_routed(): void
    {
        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 2, 'unit_price' => 100500]])->assertSessionHasErrors(['lines.0.unit_price' => 'The dealer price is above MRP.']);
        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 2, 'unit_price' => 85000, 'end_user_price' => 80000]])->assertSessionHasErrors(['lines.0.unit_price' => 'The end-user price is below the dealer price.']);
        $this->order($this->exec, [['item_code' => 'NOPE', 'quantity' => 1, 'unit_price' => 1]])->assertSessionHasErrors(['lines.0.item_code' => 'This item is not in the item list.']);
        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 1, 'unit_price' => 85000]], ['dealer_card_code' => 'C00087'])->assertSessionHasErrors(['dealer_card_code' => 'Choose a dealer from the list.']);
        $this->as(User::factory()->role(Role::Admin)->create())->post('/dealer-orders', [])->assertForbidden();
        $this->as(User::factory()->role(Role::Finance)->create())->post('/dealer-orders', [])->assertForbidden();

        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 2, 'unit_price' => 85000, 'end_user_price' => 95000], ['item_code' => 'HWPL20355', 'quantity' => 2, 'unit_price' => 15000]])->assertSessionHasNoErrors();
        $o = DealerOrder::sole();
        $this->assertSame(['PENDING', Role::Rm, 200000.0], [$o->status, $o->approver_role, (float) $o->total]);
        Storage::disk('local')->assertExists($o->po_file);

        // below MSP: the NSM, not the RM
        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 1, 'unit_price' => 80000]], ['po_number' => 'NEM/HW/78'])->assertSessionHasNoErrors();
        $below = DealerOrder::latest('id')->first();
        $this->assertSame(Role::Nsm, $below->approver_role);
        $this->as($this->rm)->post("/dealer-orders/{$below->id}/decide", ['action' => 'approve'])->assertForbidden();
        $this->as($this->rmWest)->get("/dealer-orders/{$o->id}")->assertNotFound();   // not their team
        $this->as($this->exec)->post("/dealer-orders/{$o->id}/decide", ['action' => 'approve'])->assertForbidden();   // their own

        $this->as($this->rm)->get('/dealer-orders')->assertInertia(fn (Assert $p) => $p->component('DealerOrders/Index')->has('orders', 2)->has('waiting', 1)->where('waiting.0.id', $o->id));
        $this->as($this->nsm)->get('/dealer-orders')->assertInertia(fn (Assert $p) => $p->has('waiting', 2));
    }

    public function test_return_correct_and_approve_queues_the_sales_order_with_end_user_references(): void
    {
        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 3, 'unit_price' => 85000, 'end_user_price' => 95000]])->assertSessionHasNoErrors();
        $o = DealerOrder::sole();

        $this->as($this->rm)->post("/dealer-orders/{$o->id}/decide", ['action' => 'return'])->assertSessionHasErrors(['remarks' => 'Say why, so it can be corrected.']);
        $this->as($this->rm)->post("/dealer-orders/{$o->id}/decide", ['action' => 'return', 'remarks' => 'Price must be 86,000'])->assertSessionHasNoErrors();
        $this->assertSame('RETURNED', $o->fresh()->status);

        // the end user's PO, linked before approval so the sales order carries it
        $this->endUserPo([['item_code' => 'HWPL20354', 'quantity' => 2, 'unit_price' => 95000]])->assertSessionHasNoErrors();
        $po = EndUserPo::sole();
        $poLine = $po->lines()->sole();
        $orderLine = $o->lines()->sole();
        $this->as($this->exec)->post("/end-user-pos/{$po->id}/lines/{$poLine->id}/link", ['order_line_id' => $orderLine->id, 'quantity' => 3])
            ->assertSessionHasErrors(['quantity' => 'Only 2 of the end-user PO line is still unlinked.']);
        $this->as($this->exec)->post("/end-user-pos/{$po->id}/lines/{$poLine->id}/link", ['order_line_id' => $orderLine->id, 'quantity' => 2])->assertSessionHasNoErrors();

        // a correction cannot drop below what is linked
        $this->as($this->exec)->post("/dealer-orders/{$o->id}", ['po_number' => 'NEM/HW/77', 'po_date' => '2026-11-30', 'deliver_by' => '2026-12-15',
            'lines' => [['item_code' => 'HWPL20354', 'quantity' => 1, 'unit_price' => 86000]]])->assertSessionHasErrors('lines');
        $this->as($this->exec)->post("/dealer-orders/{$o->id}", ['po_number' => 'NEM/HW/77', 'po_date' => '2026-11-30', 'deliver_by' => '2026-12-15',
            'lines' => [['item_code' => 'HWPL20354', 'quantity' => 3, 'unit_price' => 86000, 'end_user_price' => 95000]]])->assertSessionHasNoErrors();
        $this->assertSame(['PENDING', 86000.0], [$o->fresh()->status, (float) $o->lines()->sole()->unit_price]);
        $this->assertSame(1, DealerOrderLink::count(), 'the link survives the correction');

        $this->as($this->rm)->post("/dealer-orders/{$o->id}/decide", ['action' => 'approve'])->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertSame('QUEUED', $o->status);
        $job = QueueItem::where('doc_type', DocumentType::SalesOrder->value)->sole();
        $this->assertSame('dealer_order', $job->record_type);
        $this->assertSame('C07554', $job->payload['CardCode']);
        $this->assertSame('NEM/HW/77', $job->payload['U_DEALERPO']);
        $this->assertSame('RMH/PUR/12', $job->payload['U_ENDUSERPO']);
        $this->assertSame('C06120', $job->payload['U_ENDUSER']);
        $this->assertSame('IGST18', $job->payload['DocumentLines'][0]['TaxCode']);   // a Bihar dealer
        $this->assertSame(173, $job->payload['SalesPersonCode']);

        // stage F of the dealer opportunity
        $facts = app(Opportunities::class)->facts($this->opp->fresh());
        $this->assertSame([true, true, false], [$facts['customerPo'], $facts['dealerAndEndUser'], $facts['sapOrder']]);
        $job->update(['status' => QueueStatus::Posted, 'sap_key' => '6100', 'sap_docnum' => 251002]);
        $this->assertTrue(app(Opportunities::class)->facts($this->opp->fresh())['sapOrder']);
        $this->as($this->exec)->get("/opportunities/{$this->opp->id}")->assertInertia(fn (Assert $p) => $p
            ->where('dealer.orders.0.orderNumber', 251002)->has('dealer.endUserPos', 1));
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/move", ['stage' => 'F'])->assertSessionHasNoErrors();

        // once in SAP the link stays
        $this->as($this->exec)->delete('/dealer-order-links/'.DealerOrderLink::sole()->id)->assertSessionHasErrors(['quantity' => 'The sales order is in SAP already: this link stays.']);
    }

    public function test_linked_quantity_never_exceeds_the_dealer_order_across_end_user_pos(): void
    {
        $this->order($this->exec, [['item_code' => 'HWPL20354', 'quantity' => 3, 'unit_price' => 85000]])->assertSessionHasNoErrors();
        $line = DealerOrder::sole()->lines()->sole();
        $this->endUserPo([['item_code' => 'HWPL20354', 'quantity' => 2, 'unit_price' => 95000]]);
        $this->endUserPo([['item_code' => 'HWPL20354', 'quantity' => 2, 'unit_price' => 96000], ['item_code' => 'HWPL20355', 'quantity' => 1, 'unit_price' => 20000]], ['po_number' => 'B-2', 'organisation' => 'Second clinic', 'opportunity_id' => null]);
        [$a, $b] = EndUserPo::orderBy('id')->get()->all();

        $link = fn (EndUserPo $po, int $lineId, float $q) => $this->as($this->exec)->post("/end-user-pos/{$po->id}/lines/{$lineId}/link", ['order_line_id' => $line->id, 'quantity' => $q]);
        $link($a, $a->lines()->sole()->id, 2)->assertSessionHasNoErrors();
        $link($b, $b->lines()->where('item_code', 'HWPL20354')->sole()->id, 2)->assertSessionHasErrors(['quantity' => 'Only 1 left on the dealer order line.']);
        $link($b, $b->lines()->where('item_code', 'HWPL20354')->sole()->id, 1)->assertSessionHasNoErrors();
        $link($b, $b->lines()->where('item_code', 'HWPL20355')->sole()->id, 1)->assertSessionHasErrors(['quantity' => 'The items differ.']);
        $this->assertSame(3.0, (float) DealerOrderLink::sum('quantity'));

        $this->as($this->exec)->get("/end-user-pos/{$b->id}")->assertInertia(fn (Assert $p) => $p->component('DealerOrders/EndUserPo')
            ->where('po.lines.0.unlinked', 1)->has('po.lines.0.candidates', 0)->where('po.lines.0.links.0.canUnlink', true));
        $this->as($this->exec)->get('/dealer-orders')->assertInertia(fn (Assert $p) => $p->where('endUserPos.0.linked', 'Partly linked')->where('endUserPos.1.linked', 'Fully linked'));

        // a rejected order frees nothing silently, and can no longer be linked
        $this->as($this->rm)->post('/dealer-orders/'.$line->dealer_order_id.'/decide', ['action' => 'reject', 'remarks' => 'Duplicate'])->assertSessionHasNoErrors();
        $this->as($this->exec)->delete('/dealer-order-links/'.DealerOrderLink::first()->id)->assertSessionHasNoErrors();
        $link($a, $a->lines()->sole()->id, 1)->assertSessionHasErrors(['quantity' => 'A rejected dealer order cannot be linked.']);
    }

    public function test_credit_hold_and_missing_gst_rate(): void
    {
        $this->order($this->exec, [['item_code' => 'HWPL30001', 'quantity' => 1, 'unit_price' => 4000]])->assertSessionHasNoErrors();
        $noRate = DealerOrder::sole();
        $this->as($this->rm)->post("/dealer-orders/{$noRate->id}/decide", ['action' => 'approve'])->assertSessionHasErrors(['remarks' => 'Sales Support must set the GST rate of HWPL30001 first.']);

        $this->order($this->exec, [['item_code' => 'HWPL20355', 'quantity' => 1, 'unit_price' => 15000]], ['po_number' => 'NEM/HW/90'])->assertSessionHasNoErrors();
        $o = DealerOrder::latest('id')->first();
        $this->fin->down = true;
        $this->as($this->rm)->post("/dealer-orders/{$o->id}/decide", ['action' => 'approve'])->assertSessionHasErrors(['remarks' => 'SAP could not be read just now. Try again in a few minutes.']);
        $this->assertSame('PENDING', $o->fresh()->status);
        $this->fin->down = false;
        $this->fin->invoices = [['docNum' => 240001, 'date' => '2026-06-01', 'due' => '2026-07-01', 'ref' => null, 'total' => 50000.0, 'balance' => 20000.0]];
        $this->as($this->rm)->post("/dealer-orders/{$o->id}/decide", ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('CREDIT_HOLD', $o->fresh()->status);
        $this->assertSame(0, QueueItem::count());

        $this->as($this->finance)->get('/dealer-orders')->assertInertia(fn (Assert $p) => $p->has('waiting', 1));
        $this->as($this->rm)->post("/dealer-orders/{$o->id}/hold", ['action' => 'release', 'remarks' => 'x'])->assertForbidden();
        $this->as($this->finance)->post("/dealer-orders/{$o->id}/hold", ['action' => 'release', 'remarks' => 'Paid by RTGS today'])->assertSessionHasNoErrors();
        $this->assertSame('QUEUED', $o->fresh()->status);
        $this->assertSame(1, QueueItem::count());
        $this->as($this->rm)->get("/dealer-orders/{$o->id}")->assertInertia(fn (Assert $p) => $p->component('DealerOrders/Show')
            ->where('order.history.1.action', 'Approved')->where('order.history.2.action', 'Credit hold released')->where('order.history.3.action', 'Sales order queued for SAP'));
    }
}
