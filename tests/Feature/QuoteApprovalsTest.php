<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Jobs\PostQueueItem;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QueueItem;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\SapItem;
use App\Models\User;
use App\Notifications\Escalation;
use App\Notifications\QuoteDecided;
use App\Notifications\QuoteNeedsApproval;
use App\Sap\DocumentType;
use App\Sap\SapDocumentLookup;
use App\Services\CrmQueue;
use App\Services\Opportunities;
use App\Services\QueueWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeSapLookup;
use Tests\TestCase;

class QuoteApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $otherRm;

    private User $support;

    private User $exec;

    private Account $account;

    private Opportunity $opp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['crm.sap_lead_series' => 3001]);
        Queue::fake(); // the posting worker is tested on its own; here we check what gets queued
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->artisan('crm:import-items', ['file' => base_path('database/sample/items.csv'), '--apply' => true]);

        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->nsm = User::factory()->role(Role::Nsm)->create(['name' => 'Rajiv Menon']);
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->otherRm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->support = User::factory()->role(Role::Support)->create(['name' => 'Kavya Shah']);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);

        $this->account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'state' => 'TS', 'address' => 'Road 1', 'city' => 'Hyderabad', 'pin' => '500034', 'cluster_id' => $hyd->id]);
        $this->opp = app(Opportunities::class)->create($this->exec, [
            'title' => 'Logic 4K tower', 'account_id' => $this->account->id, 'contact_name' => 'Dr. X',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'direct',
            'expected_value' => 200000, 'expected_close_on' => now()->addMonth()->toDateString(), 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Tower', 'quantity' => 1]]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    /**
     * A Discounted quote with the given lines, saved and submitted by the Sales Exec.
     */
    private function submitted(array $lines, string $category = 'DQ'): QuoteVersion
    {
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/quotations", ['category' => $category]);
        $v = QuoteVersion::latest('id')->first();
        $this->as($this->exec)->put("/quotations/{$v->id}", ['lines' => $lines])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/quotations/{$v->id}/submit")->assertSessionHasNoErrors();

        return $v->refresh();
    }

    private function decide(User $who, QuoteVersion $v, string $action, ?string $remarks = null): TestResponse
    {
        return $this->as($who)->post("/approvals/{$v->id}", ['action' => $action, 'remarks' => $remarks]);
    }

    public function test_no_approval_needed_means_approved_at_once(): void
    {
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 10]]);

        $this->assertSame('APPROVED', $v->status);
        $this->assertNotNull($v->approved_at);
    }

    public function test_a_below_msp_line_needs_a_reason_before_submitting(): void
    {
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/quotations", ['category' => 'DQ']);
        $v = QuoteVersion::latest('id')->first();
        $this->as($this->exec)->put("/quotations/{$v->id}", ['lines' => [['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 22]]]);

        $this->as($this->exec)->post("/quotations/{$v->id}/submit")
            ->assertSessionHasErrors(['submit' => 'Give a reason for every line below MSP (1 missing).']);
        $this->assertSame('DRAFT', $v->refresh()->status);
    }

    public function test_rm_then_nsm_with_notifications_and_history(): void
    {
        // telescope 22% = 8.2% below MSP: beyond the RM's 5%
        $v = $this->submitted([['item_code' => 'RW-T30', 'quantity' => 1, 'discount_percent' => 22, 'msp_reason' => 'Storz offer']]);
        $this->assertSame('PENDING', $v->status);
        $this->assertSame(Role::Rm, $v->pending_role);
        $this->assertSame('Pending RM', $v->statusLabel());

        // the team's RM is told; another RM is not
        $this->assertSame(QuoteNeedsApproval::class, $this->rm->notifications()->sole()->type);
        $this->assertSame(0, $this->otherRm->notifications()->count());

        $this->as($this->rm)->get('/approvals')->assertInertia(fn (Assert $p) => $p
            ->component('Approvals/Index')
            ->has('waiting', 1)
            ->where('waiting.0.lines.0.msp', 34000)
            ->where('waiting.0.lines.0.belowMspPercent', 8.24)
            ->where('waiting.0.lines.0.mspReason', 'Storz offer')
            ->where('waiting.0.marginPercent', null)); // GM is the NSM's only
        $this->as($this->otherRm)->get('/approvals')->assertInertia(fn (Assert $p) => $p->has('waiting', 0));
        $this->decide($this->otherRm, $v, 'approve')->assertNotFound(); // not his team: cannot even see it

        $this->decide($this->rm, $v, 'approve')->assertSessionHasNoErrors();
        $v->refresh();
        $this->assertSame('Pending NSM', $v->statusLabel());
        $this->assertSame('approved by the RM, now with the NSM', explode('v1 ', $this->exec->notifications()->latest()->first()->data['title'])[1]);

        $this->as($this->nsm)->get('/approvals')->assertInertia(fn (Assert $p) => $p
            ->where('waiting.0.marginPercent', fn ($gm) => $gm !== null));
        $this->decide($this->nsm, $v, 'approve')->assertSessionHasNoErrors();

        $v->refresh();
        $this->assertSame('APPROVED', $v->status);
        $this->assertSame(['submitted', 'approve', 'approve'], $v->approvals()->orderBy('id')->pluck('action')->all());
        $this->assertSame(QuoteDecided::class, $this->exec->notifications()->latest()->first()->type);
    }

    public function test_send_back_needs_remarks_and_the_exec_revises_and_resubmits(): void
    {
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 16]]); // RM band, still above MSP
        $this->assertSame('RM · Final: RM', $v->route_summary);

        $this->decide($this->rm, $v, 'send_back')->assertSessionHasErrors(['remarks' => 'Say why, so the Sales Exec knows what to change.']);
        $this->decide($this->rm, $v, 'send_back', 'Keep it at 15%')->assertSessionHasNoErrors();
        $this->assertSame('SENT_BACK', $v->refresh()->status);
        $this->assertStringContainsString('sent back', $this->exec->notifications()->latest()->first()->data['title']);

        $this->as($this->exec)->put("/quotations/{$v->id}", ['lines' => [['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 15]]])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/quotations/{$v->id}/submit")->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $v->refresh()->status, 'within the Exec band now');
    }

    public function test_reject_ends_the_version(): void
    {
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 25, 'msp_reason' => 'Matching Olympus']]);
        $this->decide($this->rm, $v, 'reject', 'Customer is not serious')->assertSessionHasNoErrors();

        $this->assertSame('REJECTED', $v->refresh()->status);
        $this->as($this->exec)->put("/quotations/{$v->id}", ['lines' => []])->assertSessionHasErrors('lines');
        $this->as($this->exec)->post("/quotations/{$v->id}/submit")->assertSessionHasErrors('submit');

        // a new version may start
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/quotations", ['category' => 'DQ'])->assertSessionHasNoErrors();
    }

    public function test_the_rm_forwards_to_the_nsm(): void
    {
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 16]]);

        $this->decide($this->rm, $v, 'forward')->assertSessionHasErrors('remarks');
        $this->decide($this->rm, $v, 'forward', 'Needs 28% to win; NSM to decide')->assertSessionHasNoErrors();

        $v->refresh();
        $this->assertSame('Pending NSM', $v->statusLabel());
        $this->assertSame('RM → NSM · Final: NSM', $v->route_summary);
        $this->decide($this->nsm, $v, 'forward', 'x')->assertSessionHasErrors();
        $this->decide($this->nsm, $v, 'approve')->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $v->refresh()->status);
    }

    public function test_the_support_band_goes_to_sales_support(): void
    {
        // 15.2% on the Piezolith: RM band, still above its MSP
        $v = $this->submitted([['item_code' => 'RW-P3000', 'quantity' => 1, 'discount_percent' => 15.2]]);
        $this->assertSame('Pending RM', $v->statusLabel());
        $this->decide($this->support, $v, 'approve')->assertForbidden();
        $this->decide($this->rm, $v, 'send_back', 'Add the camera');

        // 31% on the camera: Support band, and 15.85% below MSP: NSM too
        $this->as($this->exec)->put("/quotations/{$v->id}", ['lines' => [
            ['item_code' => 'RW-P3000', 'quantity' => 1, 'discount_percent' => 15.2],
            ['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 31],
        ]]);
        $this->as($this->exec)->get("/quotations/{$v->id}")->assertInertia(fn (Assert $p) => $p->where('version.missingMspReasons', [1]));
        $this->as($this->exec)->put("/quotations/{$v->id}", ['lines' => [
            ['item_code' => 'RW-P3000', 'quantity' => 1, 'discount_percent' => 15.2],
            ['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 31, 'msp_reason' => 'Demo unit'],
        ]]);
        $this->as($this->exec)->post("/quotations/{$v->id}/submit")->assertSessionHasNoErrors();

        $v->refresh();
        $this->assertSame('RM → Sales Support → NSM · Final: NSM', $v->route_summary);
        $this->decide($this->rm, $v, 'approve');
        $this->assertSame('Pending Sales Support', $v->refresh()->statusLabel());
        $this->decide($this->support, $v, 'approve')->assertSessionHasNoErrors();
        $this->assertSame('Pending NSM', $v->refresh()->statusLabel());
    }

    public function test_only_the_current_step_decides_and_admin_never(): void
    {
        $v = $this->submitted([['item_code' => 'RW-T30', 'quantity' => 1, 'discount_percent' => 22, 'msp_reason' => 'x']]);

        $this->decide($this->nsm, $v, 'approve')->assertForbidden(); // RM first
        $this->decide($this->exec, $v, 'approve')->assertForbidden();
        $this->decide(User::factory()->role(Role::Admin)->create(), $v, 'approve')->assertForbidden();
        $this->assertSame('Pending RM', $v->refresh()->statusLabel());
    }

    public function test_issue_supersedes_and_queues_a_lead_bp_then_the_quotation(): void
    {
        $v1 = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 0]], 'BQ');
        $this->as($this->exec)->post("/quotations/{$v1->id}/issue")->assertSessionHasNoErrors();

        $v1->refresh();
        $this->assertSame('ISSUED', $v1->status);
        $this->assertSame(now()->addDays(30)->toDateString(), $v1->valid_until->toDateString());

        // no SAP code yet: a lead BP first, the quotation waits for it
        $bp = QueueItem::where('doc_type', 'business_partner')->sole();
        $this->assertSame('account', $bp->record_type);
        $this->assertSame('cLid', $bp->payload['CardType']);
        $quote = QueueItem::where('doc_type', 'quotation')->sole();
        $this->assertSame($bp->id, $quote->depends_on);
        $this->assertSame('{{parent.CardCode}}', $quote->payload['CardCode']);
        $this->assertSame('BQ', $quote->payload['U_QCAT']);
        Queue::assertPushed(PostQueueItem::class);

        // the opportunity may now enter C
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/move", ['stage' => 'C'])->assertSessionHasNoErrors();
        $this->assertSame('C', $this->opp->refresh()->stage->value);

        // a second issue supersedes the first and reuses the BP job
        $v2 = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 10]]);
        $this->as($this->exec)->post("/quotations/{$v2->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame('SUPERSEDED', $v1->refresh()->status);
        $this->assertSame(1, QueueItem::where('doc_type', 'business_partner')->count());
        $this->assertSame($bp->id, QueueItem::where('doc_type', 'quotation')->latest('id')->first()->depends_on);

        // only approved versions issue
        $this->as($this->exec)->post("/quotations/{$v1->id}/issue")->assertSessionHasErrors('issue');
    }

    public function test_an_account_with_a_sap_code_posts_the_quotation_alone(): void
    {
        $this->account->forceFill(['sap_card_code' => 'C20034'])->save();
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 0]]);
        $this->as($this->exec)->post("/quotations/{$v->id}/issue");

        $this->assertSame(0, QueueItem::where('doc_type', 'business_partner')->count());
        $this->assertSame('C20034', QueueItem::where('doc_type', 'quotation')->sole()->payload['CardCode']);
    }

    public function test_posting_the_lead_bp_saves_the_sap_code_on_the_account(): void
    {
        $item = app(CrmQueue::class)->add(DocumentType::BusinessPartner, 'create', 'account', $this->account->id, 1, ['CardName' => 'Sunrise'], $this->exec->id);
        $lookup = new FakeSapLookup;
        $lookup->documents['business_partner:'.$item->uuid] = ['key' => 'L00042', 'docNum' => null];
        $this->app->instance(SapDocumentLookup::class, $lookup);

        app(QueueWorker::class)->process($item->id);

        $this->assertSame('L00042', $this->account->refresh()->sap_card_code);
    }

    public function test_the_print_shows_mrp_and_net_but_never_msp_or_cost(): void
    {
        $v = $this->submitted([['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 22, 'msp_reason' => 'x']]);

        $draft = $this->as($this->exec)->get("/quotations/{$v->id}/print")->assertOk();
        $draft->assertSee('NOT VALID')->assertSee('₹60,000.00', false)->assertSee('₹46,800.00', false);
        $this->assertSame('₹1,97,200.00', (function () {
            $f = new \NumberFormatter('en_IN', \NumberFormatter::DECIMAL);
            $f->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 2);

            return '₹'.$f->format(197200);
        })(), 'Indian digit grouping');
        $draft->assertDontSee('48,000')->assertDontSee('36,000'); // MSP and cost

        $this->decide($this->rm, $v, 'approve');
        $this->as($this->exec)->post("/quotations/{$v->id}/issue");
        $this->as($this->exec)->get("/quotations/{$v->id}/print")->assertDontSee('NOT VALID');
    }

    public function test_the_exec_sees_their_submissions_read_only(): void
    {
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 16]]);
        $this->decide($this->rm, $v, 'send_back', 'Too deep');

        $this->as($this->exec)->get('/approvals')->assertInertia(fn (Assert $p) => $p
            ->has('waiting', 0)
            ->where('mine.0.status', 'Sent back')
            ->where('mine.0.lastRemark', 'Too deep'));
    }

    public function test_an_approval_waiting_a_day_escalates_to_the_nsm_once_and_resets_on_a_decision(): void
    {
        $v = $this->submitted([['item_code' => 'RW-T30', 'quantity' => 1, 'discount_percent' => 22, 'msp_reason' => 'Storz offer']]);
        $this->assertSame('PENDING', $v->status);
        Notification::fake();

        $this->artisan('crm:send-escalations')->assertSuccessful();
        Notification::assertNothingSent(); // not a day yet

        $this->travel(25)->hours();
        $this->artisan('crm:send-escalations')->assertSuccessful();
        $this->artisan('crm:send-escalations')->assertSuccessful();
        Notification::assertSentToTimes($this->nsm, Escalation::class, 1);
        Notification::assertNotSentTo($this->exec, Escalation::class);
        $this->assertNotNull($v->refresh()->escalated_at);

        // the RM decides: the wait at the next step starts again
        $this->decide($this->rm, $v, 'approve')->assertSessionHasNoErrors();
        $this->assertNull($v->refresh()->escalated_at);
    }

    public function test_issue_checks_what_sap_needs_first(): void
    {
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 0]], 'BQ');

        $this->account->forceFill(['state' => null])->save();
        $this->as($this->exec)->post("/quotations/{$v->id}/issue")->assertSessionHasErrors(['issue' => 'Set the state on Sunrise: SAP needs it for GST.']);

        $this->account->forceFill(['state' => 'TS'])->save();
        SapItem::whereKey('RW-4K')->update(['gst_rate' => null]);
        $this->as($this->exec)->post("/quotations/{$v->id}/issue")->assertSessionHasErrors(['issue' => 'Sales Support must set the GST rate of RW-4K.']);

        SapItem::whereKey('RW-4K')->update(['gst_rate' => 5]);
        config(['crm.sap_lead_series' => null]);
        $this->as($this->exec)->post("/quotations/{$v->id}/issue")
            ->assertSessionHasErrors(['issue' => 'SAP has no numbering series for new customers yet, so this customer cannot be created in SAP. Ask the CRM Admin.']);
        $this->assertSame('APPROVED', $v->refresh()->status, 'nothing changed');
        $this->assertSame(0, QueueItem::count());

        // a customer already in SAP needs no series
        $this->account->forceFill(['sap_card_code' => 'C20034'])->save();
        $this->as($this->exec)->post("/quotations/{$v->id}/issue")->assertSessionHasNoErrors();
    }

    public function test_the_quotation_carries_tax_code_warehouse_and_sales_employee(): void
    {
        $this->exec->forceFill(['sap_slp_code' => 173])->save();
        $v = $this->submitted([['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 0], ['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 0]], 'BQ');
        $this->as($this->exec)->post("/quotations/{$v->id}/issue")->assertSessionHasNoErrors();

        $q = QueueItem::where('doc_type', 'quotation')->sole()->payload;
        $this->assertSame(173, $q['SalesPersonCode']);
        $this->assertSame(['CSGST5', 'CSGST18'], array_column($q['DocumentLines'], 'TaxCode'), 'Telangana customer: CGST + SGST');
        $this->assertSame(['STK-WH', 'STK-WH'], array_column($q['DocumentLines'], 'WarehouseCode'));

        $bp = QueueItem::where('doc_type', 'business_partner')->sole()->payload;
        $this->assertSame([3001, 103, 'TS', 'UN_REGSTD_PARTY'], [$bp['Series'], $bp['GroupCode'], $bp['BPAddresses'][0]['State'], $bp['BPAddresses'][0]['GSTIN']]);
    }

    public function test_decisions_made_on_the_phone_offline_apply_only_if_the_version_is_unchanged(): void
    {
        $at = now()->subMinutes(20)->toIso8601String();
        $push = fn (User $u, QuoteVersion $v, string $action, string $seen, ?string $remarks = null) => $this->as($u)->postJson('/today/sync', [
            'client_id' => (string) Str::uuid(), 'kind' => 'quote_decision',
            'payload' => ['version_id' => $v->id, 'action' => $action, 'remarks' => $remarks, 'seen_step' => $seen, 'at' => $at],
        ]);
        $v = $this->submitted([['item_code' => 'RW-T30', 'quantity' => 1, 'discount_percent' => 22, 'msp_reason' => 'Storz offer']]);

        // Today tells each approver what waits for them
        $this->as($this->rm)->get('/today/pack')->assertJsonPath('waiting.quotes', 1);
        $this->as($this->nsm)->get('/today/pack')->assertJsonPath('waiting.quotes', 0);

        // the RM decided on the phone while it waited for the RM: applied
        $push($this->rm, $v, 'approve', 'RM')->assertJson(['status' => 'applied', 'message' => "Approved: {$v->quote_no} v1. The Sales Exec has been told."]);
        $this->assertSame('Pending NSM', $v->fresh()->statusLabel());
        // a second phone of the RM still showing the RM step: the version moved on, nothing applied
        $push($this->rm, $v, 'send_back', 'RM', 'Too low')->assertJson(['status' => 'conflict', 'canKeepMine' => false,
            'message' => 'This quotation changed while you were offline: it is now Pending NSM. Your decision was not applied.']);
        $this->assertSame('Pending NSM', $v->fresh()->statusLabel());

        // the same rules as on the screen: a send-back needs remarks; only the step's approver decides
        $push($this->nsm, $v, 'send_back', 'NSM')->assertJson(['status' => 'failed'])->assertJsonPath('errors.remarks', 'Say why, so the Sales Exec knows what to change.');
        $push($this->support, $v, 'approve', 'NSM')->assertJson(['status' => 'failed', 'message' => 'This quotation is not waiting for you.']);
        $push($this->otherRm, $v, 'approve', 'NSM')->assertJson(['status' => 'failed', 'message' => 'This quotation is not one you can see.']);
        $this->as($this->rm)->postJson('/today/sync', ['client_id' => (string) Str::uuid(), 'kind' => 'quote_decision',
            'payload' => ['version_id' => $v->id, 'action' => 'delete', 'seen_step' => 'NSM', 'at' => $at]])->assertJson(['status' => 'failed']);

        $push($this->nsm, $v, 'approve', 'NSM')->assertJson(['status' => 'applied']);
        $this->assertSame('APPROVED', $v->fresh()->status);
        $this->assertSame(['submitted', 'approve', 'approve'], $v->approvals()->orderBy('id')->pluck('action')->all());
        $this->assertSame(QuoteDecided::class, $this->exec->notifications()->latest()->first()->type);
    }
}
