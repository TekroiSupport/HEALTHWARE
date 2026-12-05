<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\LibraryItem;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\Tender;
use App\Models\User;
use App\Notifications\TenderUpdate;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TendersTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execPune;

    private User $admin;

    private Account $gandhi;

    private Account $ruby;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->nsm = User::factory()->role(Role::Nsm)->create(['name' => 'Rajiv']);
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $this->nsm->id, 'name' => 'Priya']);
        $this->execPune->clusters()->attach($pune);
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->gandhi = Account::forceCreate(['company' => 'HWPL', 'name' => 'Gandhi Hospital', 'classification' => 'GOVERNMENT', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $this->ruby = Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruby Hall', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Pune', 'cluster_id' => $pune->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function capture(User $by, array $o = [])
    {
        return $this->as($by)->post('/tenders', [...[
            'portal' => 'GEM', 'reference' => 'GEM/2026/B/5412345', 'title' => 'Intra-operative ultrasound · 2 units', 'account_id' => $this->gandhi->id,
            'item' => 'Intra-operative ultrasound with laparoscopic transducer', 'quantity' => 2, 'estimated_value' => 4500000,
            'principal_id' => Principal::where('code', 'BK')->value('id'), 'product' => 'BK_ULTRASOUND',
            'published_on' => '2026-11-20', 'pre_bid_on' => '2026-12-04', 'bid_due_on' => '2026-12-15', 'financial_opening_on' => '2026-12-28',
        ], ...$o]);
    }

    private function tender(): Tender
    {
        return Tender::latest('id')->first();
    }

    public function test_capture_and_who_sees_tenders(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->capture($this->exec)->assertSessionHasNoErrors()->assertRedirect();
        $t = $this->tender();
        $this->assertSame(['CAPTURED', $this->exec->id, 2, 4500000.0, '2026-12-15'], [$t->stage, $t->owner_id, $t->quantity, $t->estimated_value, $t->bid_due_on->toDateString()]);

        $this->capture($this->exec)->assertSessionHasErrors(['reference' => 'This tender is captured already.']);
        $this->capture($this->exec, ['portal' => 'CPPP'])->assertSessionHasNoErrors(); // the same number on another portal is another tender
        $this->capture($this->exec, ['reference' => 'X1', 'account_id' => $this->ruby->id])->assertNotFound();
        $this->capture($this->exec, ['reference' => 'X2', 'owner_id' => $this->execPune->id])->assertStatus(422);
        $this->capture($this->exec, ['reference' => 'X3', 'portal' => 'EBAY'])->assertSessionHasErrors('portal');
        // national roles outside sales read tenders but do not work them
        $warehouse = User::factory()->role(Role::Warehouse)->create();
        $this->as($warehouse)->post("/tenders/{$t->id}/recommend", ['recommendation' => 'GO', 'reason' => 'x'])->assertForbidden();
        $this->capture($this->admin, ['reference' => 'X4'])->assertForbidden();
        $this->capture($this->rm, ['reference' => 'X5', 'owner_id' => $this->exec->id])->assertSessionHasNoErrors();
        $this->assertSame($this->exec->id, $this->tender()->owner_id);

        $this->as($this->exec)->get('/tenders')->assertInertia(fn (Assert $p) => $p->component('Tenders/Index')->has('tenders', 3)
            ->where('tenders.0.dueInDays', 12)->where('tenders.0.stageLabel', 'Captured')->where('groupBy', 'owner'));
        $this->as($this->execPune)->get('/tenders')->assertInertia(fn (Assert $p) => $p->has('tenders', 0));
        $this->as($this->execPune)->get("/tenders/{$t->id}")->assertNotFound();
        $this->as($this->nsm)->get('/tenders')->assertInertia(fn (Assert $p) => $p->where('groupBy', 'region')->where('groups.0.name', 'South')->where('groups.0.count', 3)
            ->where('groups.0.dueSoon', 0));
        $this->as($this->exec)->get('/tenders?q=CPPP')->assertInertia(fn (Assert $p) => $p->has('tenders', 0));
        $this->as($this->exec)->get('/tenders?view=closed')->assertInertia(fn (Assert $p) => $p->has('tenders', 0));
    }

    public function test_go_no_go_goes_to_the_rm_or_above_one_crore_to_the_nsm(): void
    {
        Notification::fake();
        $this->capture($this->exec);
        $t = $this->tender();
        $go = fn (User $u, string $rec = 'GO', string $reason = 'Specs match bk5000') => $this->as($u)->post("/tenders/{$t->id}/recommend",
            ['recommendation' => $rec, 'reason' => $reason, 'eligible' => true, 'emdCapacity' => true, 'l1Realistic' => false]);

        $go($this->exec, 'GO', '')->assertSessionHasErrors('reason');
        $go($this->exec)->assertSessionHasNoErrors();
        $t->refresh();
        $this->assertSame(['GO_PENDING', 'RM', 'GO'], [$t->stage, $t->approver_role, $t->recommendation]);
        Notification::assertSentTo($this->rm, TenderUpdate::class, fn ($n) => $n->title === 'Go recommended: GEM/2026/B/5412345');
        $this->as($this->rm)->get("/tenders/{$t->id}")->assertInertia(fn (Assert $p) => $p->where('canDecide', true)
            ->where('tender.checklist', fn ($c) => collect($c)->pluck('ok')->all() === [true, false, true, true, false]));
        $this->as($this->exec)->get("/tenders/{$t->id}")->assertInertia(fn (Assert $p) => $p->where('canDecide', false));

        // sent back: with remarks, to Captured
        $this->as($this->rm)->post("/tenders/{$t->id}/decide", ['agree' => false])->assertSessionHasErrors('remarks');
        $this->as($this->rm)->post("/tenders/{$t->id}/decide", ['agree' => false, 'remarks' => 'Check the battery clause first'])->assertSessionHasNoErrors();
        $this->assertSame(['CAPTURED', 'Check the battery clause first'], [$t->fresh()->stage, $t->fresh()->decision_remarks]);
        Notification::assertSentTo($this->exec, TenderUpdate::class, fn ($n) => $n->title === 'Go / no-go sent back: GEM/2026/B/5412345');
        $this->as($this->rm)->post("/tenders/{$t->id}/decide", ['agree' => true])->assertForbidden();

        // above ₹1 Cr: the NSM decides, not the RM
        $this->as($this->exec)->put("/tenders/{$t->id}", [...$this->fields($t), 'estimated_value' => 12000000])->assertSessionHasNoErrors();
        $go($this->exec)->assertSessionHasNoErrors();
        $this->assertSame('NSM', $t->fresh()->approver_role);
        Notification::assertSentTo($this->nsm, TenderUpdate::class);
        $this->as($this->rm)->post("/tenders/{$t->id}/decide", ['agree' => true])->assertForbidden();
        $this->as($this->admin)->post("/tenders/{$t->id}/decide", ['agree' => true])->assertForbidden();
        $this->as($this->nsm)->post("/tenders/{$t->id}/decide", ['agree' => true])->assertSessionHasNoErrors();
        $this->assertSame('GO', $t->fresh()->stage);
        $go($this->exec)->assertSessionHasErrors('recommendation');

        // a no-go agreed closes the tender
        $this->capture($this->exec, ['reference' => 'GEM/2026/B/1']);
        $n = $this->tender();
        $this->as($this->exec)->post("/tenders/{$n->id}/recommend", ['recommendation' => 'NO_GO', 'reason' => 'Specs favour a competitor'])->assertSessionHasNoErrors();
        $this->as($this->rm)->post("/tenders/{$n->id}/decide", ['agree' => true])->assertSessionHasNoErrors();
        $this->assertSame(['NO_GO', now()->toDateString()], [$n->fresh()->stage, $n->fresh()->closed_on->toDateString()]);
        $this->as($this->exec)->put("/tenders/{$n->id}", $this->fields($n))->assertStatus(422); // closed
    }

    private function fields(Tender $t): array
    {
        return ['portal' => $t->portal, 'reference' => $t->reference, 'title' => $t->title, 'account_id' => $t->account_id, 'item' => $t->item,
            'quantity' => $t->quantity, 'estimated_value' => $t->estimated_value, 'bid_due_on' => $t->bid_due_on?->toDateString()];
    }

    public function test_compliance_emd_bid_and_result(): void
    {
        $this->capture($this->exec);
        $t = $this->tender();
        $t->update(['stage' => 'GO']);

        // clauses pasted from the tender document; a line without a number is skipped
        $this->as($this->exec)->post("/tenders/{$t->id}/clauses", ['paste' => "3.1 | Transducers: convex, linear, laparoscopic\n3.2\tNeedle guidance software\njust a heading\n3.4 | Battery backup 60 min"])
            ->assertSessionHasNoErrors()->assertSessionHas('status', '3 clauses added.');
        $this->as($this->exec)->post("/tenders/{$t->id}/clauses", ['paste' => 'nothing useful'])->assertSessionHasErrors('paste');
        [$c1, $c2, $c3] = $t->clauses()->get()->all();
        $spec = LibraryItem::create(['company' => 'HWPL', 'type' => 'SPEC_SHEET', 'title' => 'bk5000 spec sheet', 'languages' => ['EN']]);
        $price = LibraryItem::create(['company' => 'HWPL', 'type' => 'DEALER_PRICE_LIST', 'title' => 'Dealer prices', 'languages' => ['EN']]);
        $this->as($this->exec)->put("/tenders/{$t->id}/clauses/{$c1->id}", ['status' => 'COMPLIED', 'response' => ''])->assertSessionHasErrors('response');
        $this->as($this->exec)->put("/tenders/{$t->id}/clauses/{$c1->id}", ['status' => 'COMPLIED', 'response' => 'X12C4, X18L5s, N13C5', 'source_library_item_id' => $price->id])->assertNotFound();
        $this->as($this->exec)->put("/tenders/{$t->id}/clauses/{$c1->id}", ['status' => 'COMPLIED', 'response' => 'X12C4, X18L5s, N13C5', 'source_library_item_id' => $spec->id])->assertSessionHasNoErrors();
        $this->as($this->exec)->put("/tenders/{$t->id}/clauses/{$c2->id}", ['status' => 'COMPLIED', 'response' => 'Standard'])->assertSessionHasNoErrors();

        // not yet: a clause without an answer, no EMD
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'SUBMITTED'])->assertSessionHasErrors(['clauses' => '1 clause has no answer yet.', 'emd']);
        $this->as($this->exec)->put("/tenders/{$t->id}/clauses/{$c3->id}", ['status' => 'DEVIATION', 'response' => '45 min', 'source_note' => 'bk5000 manual p. 12'])->assertSessionHasNoErrors();
        $this->as($this->exec)->get("/tenders/{$t->id}")->assertInertia(fn (Assert $p) => $p->where('tender.compliance.percent', 66.7)->where('tender.compliance.deviation', 1)
            ->where('tender.clauses.0.source', 'bk5000 spec sheet')->where('tender.clauses.2.source', 'bk5000 manual p. 12'));

        $this->as($this->exec)->post("/tenders/{$t->id}/emd", ['emd_status' => 'SUBMITTED'])->assertSessionHasErrors('emd_amount');
        $this->as($this->exec)->post("/tenders/{$t->id}/emd", ['emd_status' => 'REFUNDED'])->assertSessionHasErrors('emd_status');
        $this->as($this->exec)->post("/tenders/{$t->id}/emd", ['emd_status' => 'SUBMITTED', 'emd_amount' => 90000, 'emd_instrument' => 'BG', 'emd_reference' => 'HDFC BG 4471', 'emd_valid_until' => '2027-06-30'])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'SUBMITTED'])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'WON'])->assertSessionHasErrors('stage');
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'TECHNICAL'])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'FINANCIAL'])->assertSessionHasNoErrors();

        // the result: our price and rank, and the others'
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'WON'])->assertSessionHasErrors('result');
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'WON', 'our_price' => 4100000, 'our_rank' => 2, 'bids' => []])->assertSessionHasErrors(['result' => 'Only L1 wins: our rank is L2.']);
        $this->as($this->exec)->post("/tenders/{$t->id}/move", ['to' => 'WON', 'our_price' => 4100000, 'our_rank' => 1,
            'bids' => [['bidder' => 'Mindray', 'price' => 4400000, 'rank' => 2], ['bidder' => 'Storz dealer', 'price' => 4900000, 'rank' => 3]]])->assertSessionHasNoErrors();
        $t->refresh();
        $this->assertSame(['WON', 1, 4100000.0, 2], [$t->stage, $t->our_rank, $t->our_price, $t->bids()->count()]);
        // closed: nothing changes but the link to its opportunity
        $this->as($this->exec)->post("/tenders/{$t->id}/clauses", ['paste' => '9 | x'])->assertStatus(422);
        $opp = app(Opportunities::class)->create($this->exec, ['title' => 'Gandhi IOUS tender', 'account_id' => $this->gandhi->id, 'contact_name' => 'Purchase officer',
            'principal_id' => Principal::where('code', 'BK')->value('id'), 'channel' => 'direct', 'expected_value' => 4100000, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE'],
            [['product' => 'BK_ULTRASOUND', 'description' => 'IOUS', 'quantity' => 2]]);
        $this->as($this->exec)->post("/tenders/{$t->id}/opportunity", ['opportunity_id' => $opp->id])->assertSessionHasNoErrors();
        $this->assertSame($opp->id, $t->fresh()->opportunity_id);
        $this->as($this->exec)->get("/tenders/{$t->id}")->assertInertia(fn (Assert $p) => $p->where('tender.result.bids.0.bidder', 'Mindray')->where('tender.opportunity.title', 'Gandhi IOUS tender'));

        // cancelled by the buyer, with the reason; lost when not qualified
        $this->capture($this->exec, ['reference' => 'GEM/2026/B/2']);
        $x = $this->tender();
        $this->as($this->exec)->post("/tenders/{$x->id}/move", ['to' => 'CANCELLED'])->assertSessionHasErrors('reason');
        $this->as($this->exec)->post("/tenders/{$x->id}/move", ['to' => 'CANCELLED', 'reason' => 'Retendered with new specs'])->assertSessionHasNoErrors();
        $this->assertSame(['CANCELLED', 'Retendered with new specs'], [$x->fresh()->stage, $x->fresh()->closed_reason]);
        $this->as($this->execPune)->post("/tenders/{$x->id}/move", ['to' => 'CANCELLED', 'reason' => 'x'])->assertNotFound();
    }

    public function test_log_reminders_and_the_win_rate_report(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->capture($this->exec, ['pre_bid_on' => '2026-12-02', 'bid_due_on' => '2026-12-04']);
        $t = $this->tender();

        $this->as($this->exec)->post("/tenders/{$t->id}/log", ['kind' => 'REPRESENTATION', 'logged_on' => '2026-11-30', 'clause_no' => '3.4', 'raised_by' => 'Mindray',
            'summary' => 'Asks to relax battery backup to 30 min', 'response_due_on' => '2026-12-03'])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/tenders/{$t->id}/log", ['kind' => 'GOSSIP', 'logged_on' => '2026-11-30', 'raised_by' => 'x', 'summary' => 'x'])->assertSessionHasErrors('kind');
        $entry = $t->log()->sole();
        $this->as($this->exec)->put("/tenders/{$t->id}/log/{$entry->id}", ['status' => 'ANSWERED', 'response' => 'Buyer kept 60 min'])->assertSessionHasNoErrors();
        $this->assertSame(['ANSWERED', 'Buyer kept 60 min'], [$entry->fresh()->status, $entry->fresh()->response]);

        // pre-bid tomorrow, bid due in 3 days: one reminder each, popping up; the bid due one also to the RM
        $this->artisan('crm:tender-reminders')->expectsOutputToContain('2 tender reminders sent.')->assertSuccessful();
        Notification::assertSentTo($this->exec, TenderUpdate::class, fn ($n) => $n->title === 'Pre-bid meeting tomorrow: GEM/2026/B/5412345' && $n->popup);
        Notification::assertSentTo($this->exec, TenderUpdate::class, fn ($n) => $n->title === 'Bid due in 3 days: GEM/2026/B/5412345');
        Notification::assertSentTo($this->rm, TenderUpdate::class, fn ($n) => $n->title === 'Bid due in 3 days: GEM/2026/B/5412345');
        $this->artisan('crm:tender-reminders')->expectsOutputToContain('0 tender reminders sent.');

        // T01: won and lost in the period, by count and value
        Tender::create([...$t->only(['company', 'portal', 'title', 'account_id', 'item', 'quantity', 'owner_id']), 'reference' => 'W1', 'estimated_value' => 3000000, 'stage' => 'WON', 'closed_on' => '2026-12-01']);
        Tender::create([...$t->only(['company', 'portal', 'title', 'account_id', 'item', 'quantity', 'owner_id']), 'reference' => 'L1', 'estimated_value' => 1000000, 'stage' => 'LOST', 'closed_on' => '2026-12-01']);
        Tender::create([...$t->only(['company', 'portal', 'title', 'account_id', 'item', 'quantity', 'owner_id']), 'reference' => 'L0', 'estimated_value' => 9000000, 'stage' => 'LOST', 'closed_on' => '2026-10-01']);
        $this->as($this->exec)->get('/reports/T01?period=2026-12')->assertInertia(fn (Assert $p) => $p->component('Reports/Show')->where('rows.0.owner', 'Anand Rao')
            ->where('rows.0.won', 1)->where('rows.0.lost', 1)->where('rows.0.rate', 50)->where('rows.0.valueRate', 75)->where('rows.0.open', 1)->where('totals.won', 1));
        $this->as($this->execPune)->get('/reports/T01?period=2026-12')->assertInertia(fn (Assert $p) => $p->where('rows', []));
        $codes = array_column($this->as($this->exec)->get('/reports')->viewData('page')['props']['reports'], 'code');
        $this->assertContains('T01', $codes);
        $this->as($this->exec)->get('/reports/T01/excel?period=2026-12')->assertOk();
    }
}
