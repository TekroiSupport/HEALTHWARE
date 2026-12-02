<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Demo;
use App\Models\DemoUnit;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\PcpndtDocument;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\Region;
use App\Models\User;
use App\Notifications\DemoUpdate;
use App\Sap\DocumentType;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Demos, part 2: PCPNDT, dispatch and return (inventory transfers in SAP), feedback, close.
 */
class DemoMovementTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $execPune;

    private User $approver;

    private User $cae;

    private User $otherCae;

    private User $wh;

    private User $reg;

    private Account $account;

    private Opportunity $opp;

    private DemoUnit $us1001;

    private DemoUnit $rw2001;

    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.sap_lead_series' => 3001]);
        Queue::fake(); // the posting worker is tested on its own; here we check what gets queued
        Storage::fake('local');
        // the settings, as config/crm.php defaults them, whatever the environment says
        config(['crm.demo_site_warehouse' => 'DEMO-CUS', 'crm.demo_return_partners' => ['DEMO-HYD' => 'C00963', 'DEMO-MUM' => 'C00967']]);
        $this->travelTo('2027-01-04 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->artisan('crm:import-items', ['file' => base_path('database/sample/items.csv'), '--apply' => true]);

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->artisan('crm:import-demo-units', ['file' => base_path('database/sample/demo-units.csv'), '--apply' => true]);
        $this->us1001 = DemoUnit::where('serial', 'US-1001')->sole();
        $this->rw2001 = DemoUnit::where('serial', 'RW-2001')->sole();

        $nsm = User::factory()->role(Role::Nsm)->create();
        $rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id]);
        $this->execPune->clusters()->attach($pune);
        $this->approver = User::factory()->role(Role::DemoApprover)->create();
        $this->cae = User::factory()->role(Role::ClinicalApps)->create(['name' => 'Priyanka S.']);
        $this->otherCae = User::factory()->role(Role::ClinicalApps)->create();
        $this->wh = User::factory()->role(Role::Warehouse)->create();
        $this->reg = User::factory()->role(Role::Regulatory)->create();

        $this->account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'state' => 'TS', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $this->opp = app(Opportunities::class)->create($this->exec, [
            'title' => 'bk5000 for urology', 'account_id' => $this->account->id, 'contact_name' => 'Dr. Kavitha Reddy',
            'principal_id' => Principal::where('code', 'BK')->value('id'), 'channel' => 'direct',
            'expected_value' => 2800000, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE',
        ], [['product' => 'BK_ULTRASOUND', 'description' => 'bk5000', 'quantity' => 1, 'unit_value' => 2800000]]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    /**
     * A demo requested and approved with the engineer allocated.
     */
    private function approved(DemoUnit $unit, string $start = '2027-01-11', string $end = '2027-01-14'): Demo
    {
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/demos", [
            'unit_id' => $unit->id, 'starts_on' => $start, 'ends_on' => $end, 'site' => 'Sunrise, urology OT', 'reason' => 'Compare',
            'lines' => $unit->is_ultrasound ? [['item_code' => 'BK-5000', 'quantity' => 1], ['item_code' => 'BK-BGK', 'quantity' => 2]] : [],
        ])->assertSessionHasNoErrors();
        $d = Demo::latest('id')->first();
        $this->as($this->approver)->post("/demos/{$d->id}/approve", ['cae_id' => $this->cae->id])->assertSessionHasNoErrors();

        return $d->refresh();
    }

    private function uploadAll(Demo $d, User $who): void
    {
        foreach (['REGISTRATION', 'FORM_F', 'FORM_A', 'SONOLOGIST'] as $code) {
            $this->as($who)->post("/demos/{$d->id}/pcpndt/documents", ['doc_type' => $code, 'file' => UploadedFile::fake()->create("{$code}.pdf", 200, 'application/pdf')])
                ->assertSessionHasNoErrors();
        }
    }

    public function test_pcpndt_must_be_cleared_by_regulatory_before_an_ultrasound_unit_moves(): void
    {
        $d = $this->approved($this->us1001);
        $this->assertSame('PCPNDT_PENDING', $d->status);
        $this->as($this->wh)->post("/demos/{$d->id}/dispatch")->assertSessionHasErrors(['status' => 'A demo that is pcpndt pending cannot be dispatched.']);

        // the Sales Exec may upload what they collected; others not
        $this->as($this->wh)->post("/demos/{$d->id}/pcpndt/documents", ['doc_type' => 'FORM_F', 'file' => UploadedFile::fake()->create('f.pdf', 10)])->assertForbidden();
        $this->as($this->exec)->post("/demos/{$d->id}/pcpndt/documents", ['doc_type' => 'FORM_F', 'file' => UploadedFile::fake()->create('f.exe', 10)])
            ->assertSessionHasErrors(['file' => 'Upload a PDF or a photo (JPG or PNG).']);
        $this->as($this->exec)->post("/demos/{$d->id}/pcpndt/documents", ['doc_type' => 'FORM_F', 'file' => UploadedFile::fake()->create('form-f.pdf', 100, 'application/pdf')])
            ->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists(PcpndtDocument::sole()->path);

        $this->as($this->exec)->post("/demos/{$d->id}/pcpndt/clear", ['valid_until' => '2027-12-31'])->assertForbidden();
        $this->as($this->reg)->post("/demos/{$d->id}/pcpndt/clear", ['valid_until' => '2027-12-31'])
            ->assertSessionHasErrors(['pcpndt' => 'Upload: PCPNDT registration certificate, Site declaration (Form A), Radiologist / sonologist registration.']);

        $this->uploadAll($d, $this->reg);
        $this->as($this->reg)->post("/demos/{$d->id}/pcpndt/clear", ['valid_until' => '2027-01-13'])
            ->assertSessionHasErrors(['pcpndt' => 'The registration must be valid until the demo ends (14 Jan 2027).']);

        Notification::fake();
        $this->as($this->reg)->post("/demos/{$d->id}/pcpndt/clear", ['valid_until' => '2027-12-31'])->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $d->refresh()->status);
        Notification::assertSentTo([$this->exec, $this->cae, $this->wh], DemoUpdate::class);

        // the next ultrasound demo at the same site reuses the clearance
        $next = $this->approved(DemoUnit::where('serial', 'US-1002')->sole(), '2027-02-01', '2027-02-03');
        $this->assertSame('APPROVED', $next->status);

        // the documents are for those who see a demo at the site
        $doc = PcpndtDocument::first();
        $this->as($this->exec)->get("/pcpndt-documents/{$doc->id}")->assertOk()->assertDownload($doc->original_name);
        $this->as($this->execPune)->get("/pcpndt-documents/{$doc->id}")->assertNotFound();
        $this->as($this->reg)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->where('pcpndt.validUntil', '31 Dec 2027')->where('pcpndt.covers', true)
            ->has('pcpndt.documents', 4)->has('pcpndt.documents.1.files', 2));
    }

    public function test_dispatch_and_return_are_queued_as_inventory_transfers(): void
    {
        $d = $this->approved($this->rw2001, '2027-01-05', '2027-01-06');
        $this->assertSame('APPROVED', $d->status);

        $this->as($this->exec)->post("/demos/{$d->id}/dispatch")->assertForbidden();
        $this->as($this->wh)->post("/demos/{$d->id}/dispatch", ['remarks' => 'Docket 4471'])->assertSessionHasNoErrors();

        $d->refresh();
        $this->assertSame('DISPATCHED', $d->status);
        $this->assertSame('Sunrise', $this->rw2001->refresh()->location);
        $this->assertSame('OUT', $this->rw2001->state()['code']);

        // a new customer: its business partner is queued first, and the transfer waits for it
        $bp = QueueItem::where('doc_type', DocumentType::BusinessPartner->value)->sole();
        $out = QueueItem::where('doc_type', DocumentType::DemoDelivery->value)->sole();
        $this->assertSame($bp->id, $out->depends_on);
        $this->assertSame('{{parent.CardCode}}', $out->payload['CardCode']);
        $this->assertSame(['DEMO-HYD', 'DEMO-CUS', 'DM-'.(1000 + $d->id)], [$out->payload['FromWarehouse'], $out->payload['ToWarehouse'], $out->payload['U_DemoNo']]);
        $this->assertSame('RW-2001', $out->payload['StockTransferLines'][0]['SerialNumbers'][0]['InternalSerialNumber']);
        $this->as($this->exec)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->where('postings.0.label', 'Demo dispatch')->where('postings.0.status', 'pending'));

        // the engineer marks it at site; another engineer may not
        $this->as($this->otherCae)->post("/demos/{$d->id}/arrive")->assertNotFound();
        $this->as($this->cae)->post("/demos/{$d->id}/arrive")->assertSessionHasNoErrors();
        $this->assertSame('AT_SITE', $d->refresh()->status);

        $this->travelTo('2027-01-08 11:00:00');
        $this->as($this->wh)->post("/demos/{$d->id}/return", ['returned_on' => '2027-01-09', 'condition' => 'GOOD'])
            ->assertSessionHasErrors(['returned_on' => 'The return date must be between the dispatch date and today.']);
        $this->as($this->wh)->post("/demos/{$d->id}/return", ['returned_on' => '2027-01-08', 'condition' => 'NEEDS_SERVICE'])
            ->assertSessionHasErrors(['remarks' => 'Say what needs service.']);
        $this->as($this->wh)->post("/demos/{$d->id}/return", ['returned_on' => '2027-01-08', 'condition' => 'GOOD', 'remarks' => 'Kit complete'])->assertSessionHasNoErrors();

        $d->refresh();
        $this->assertSame('RETURNED', $d->status);
        $this->assertSame('2027-01-08', $d->returned_on->toDateString());
        $this->assertSame('Demo Stock Warehouse - Hyderabad', $this->rw2001->refresh()->location);
        $this->assertSame('FREE', $this->rw2001->state()['code']);   // free again from the day it is back

        $back = QueueItem::where('doc_type', DocumentType::DemoReturn->value)->sole();
        $this->assertSame($out->id, $back->depends_on);
        $this->assertSame(['C00963', 'DEMO-CUS', 'DEMO-HYD'], [$back->payload['CardCode'], $back->payload['FromWarehouse'], $back->payload['ToWarehouse']]);
    }

    public function test_an_existing_customer_needs_no_business_partner_first(): void
    {
        $this->account->forceFill(['sap_card_code' => 'C00320'])->save();
        $d = $this->approved($this->rw2001, '2027-01-05', '2027-01-06');
        $this->as($this->wh)->post("/demos/{$d->id}/dispatch")->assertSessionHasNoErrors();

        $out = QueueItem::sole();
        $this->assertNull($out->depends_on);
        $this->assertSame('C00320', $out->payload['CardCode']);
    }

    public function test_d7_a_unit_still_out_on_another_demo_cannot_be_dispatched(): void
    {
        $first = $this->approved($this->rw2001, '2027-01-05', '2027-01-06');
        $this->as($this->wh)->post("/demos/{$first->id}/dispatch")->assertSessionHasNoErrors();
        $later = $this->approved($this->rw2001, '2027-01-20', '2027-01-21');   // accepted: free after 13 Jan on paper

        $this->travelTo('2027-01-19 10:00:00');
        $this->as($this->wh)->post("/demos/{$later->id}/dispatch")
            ->assertSessionHasErrors(['dispatch' => "RW-2001 is still out on {$first->demo_no} at Sunrise (due back 6 Jan 2027). It can leave once it is back in the warehouse."]);
        $this->as($this->wh)->get('/demos?tab=units')->assertInertia(fn (Assert $p) => $p
            ->where('units', fn ($units) => collect($units)->firstWhere('serial', 'RW-2001')['overdue'] === true));

        $this->as($this->wh)->post("/demos/{$first->id}/return", ['returned_on' => '2027-01-19', 'condition' => 'GOOD'])->assertSessionHasNoErrors();
        $this->as($this->wh)->post("/demos/{$later->id}/dispatch")->assertSessionHasNoErrors();
    }

    public function test_a_unit_without_a_branch_for_its_warehouse_is_not_sent_out(): void
    {
        $this->rw2001->update(['warehouse_code' => 'DEMO-XYZ']);
        $d = $this->approved($this->rw2001, '2027-01-05', '2027-01-06');
        $this->as($this->wh)->post("/demos/{$d->id}/dispatch")
            ->assertSessionHasErrors(['dispatch' => 'No Healthware branch is set for demo warehouse DEMO-XYZ, so the return could not be posted. Ask the CRM Admin to add it.']);
        $this->assertSame(0, QueueItem::count());
    }

    public function test_the_engineer_gives_feedback_and_the_requester_closes(): void
    {
        $d = $this->approved($this->rw2001, '2027-01-05', '2027-01-06');
        $this->as($this->wh)->post("/demos/{$d->id}/dispatch");
        $this->travelTo('2027-01-07 10:00:00');
        $this->as($this->wh)->post("/demos/{$d->id}/return", ['returned_on' => '2027-01-07', 'condition' => 'GOOD']);

        $codes = array_column(Lookup::options(LookupList::DemoFeedbackQuestion), 'code');
        $this->as($this->cae)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->where('can.feedback', true)->has('questions', 6));
        $this->as($this->otherCae)->post("/demos/{$d->id}/feedback", [])->assertNotFound();

        $this->as($this->cae)->post("/demos/{$d->id}/feedback", ['scores' => [$codes[0] => 5, $codes[1] => 7]])
            ->assertSessionHasErrors(['report' => "Write the engineer's report.", 'given_by' => 'Say who gave the feedback.', 'scores' => 'Rate every question from 1 to 5 (5 missing).']);

        Notification::fake();
        $this->as($this->cae)->post("/demos/{$d->id}/feedback", [
            'report' => 'Three cases, image quality praised', 'given_by' => 'Dr. Kavitha Reddy, HOD Urology', 'remarks' => 'Wants a quote',
            'scores' => array_combine($codes, [5, 4, 4, 3, 5, 4]),
        ])->assertSessionHasNoErrors();

        $d->refresh();
        $this->assertSame('FEEDBACK_DONE', $d->status);
        $this->assertSame('4.2', (string) $d->feedback_score);
        $this->assertSame(6, $d->feedback()->count());
        Notification::assertSentTo($this->exec, DemoUpdate::class, fn ($n) => str_contains($n->title, '4.2 / 5'));

        $this->as($this->wh)->post("/demos/{$d->id}/close")->assertForbidden();
        $this->as($this->exec)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->where('can.close', true)->where('feedback.score', 4.2)->has('feedback.answers', 6));
        $this->as($this->exec)->post("/demos/{$d->id}/close")->assertSessionHasNoErrors();
        $this->assertSame('CLOSED', $d->refresh()->status);
        $this->assertNotNull($d->closed_at);
    }
}
