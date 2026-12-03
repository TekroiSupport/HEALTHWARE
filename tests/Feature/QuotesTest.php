<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\SapItem;
use App\Models\User;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class QuotesTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private Opportunity $rwOpp;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->artisan('crm:import-items', ['file' => base_path('database/sample/items.csv'), '--apply' => true])->assertSuccessful();

        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id]);
        $this->exec->clusters()->attach($hyd);

        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $this->rwOpp = $this->opportunity($account, 'RW');
    }

    private function opportunity(Account $account, string $principal): Opportunity
    {
        return app(Opportunities::class)->create($this->exec, [
            'title' => 'Logic 4K tower', 'account_id' => $account->id, 'contact_name' => 'Dr. X',
            'principal_id' => Principal::where('code', $principal)->value('id'), 'channel' => 'direct',
            'expected_value' => 200000, 'expected_close_on' => now()->addMonth()->toDateString(), 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Tower', 'quantity' => 1]]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function start(string $category = 'DQ', ?Opportunity $o = null): QuoteVersion
    {
        $o ??= $this->rwOpp;
        $this->as($this->exec)->post("/opportunities/{$o->id}/quotations", ['category' => $category])->assertSessionHasNoErrors();

        return QuoteVersion::where('opportunity_id', $o->id)->latest('id')->first();
    }

    private function save(QuoteVersion $v, array $lines, ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->exec)->put("/quotations/{$v->id}", ['lines' => $lines]);
    }

    public function test_the_sample_items_and_richard_wolf_bands_are_loaded(): void
    {
        $this->assertSame(13, SapItem::count());
        $this->assertSame([
            ['upTo' => 15.0, 'approver' => null],
            ['upTo' => 30.0, 'approver' => Role::Rm],
            ['upTo' => null, 'approver' => Role::Support],
        ], Principal::where('code', 'RW')->sole()->routingBands());
    }

    public function test_within_the_exec_band_needs_no_approval(): void
    {
        $v = $this->start();
        $this->assertSame('QT-'.(1000 + $this->rwOpp->id), $v->quote_no);
        $this->assertSame('Discounted Quote 1', $v->categoryLabel());

        $this->save($v, [['item_code' => 'RW-4K', 'quantity' => 2, 'discount_percent' => 12]])->assertSessionHasNoErrors();

        $v->refresh();
        $line = $v->lines()->sole();
        $this->assertEquals(88000, $line->net_unit);
        $this->assertEquals(176000, $line->net_total);
        $this->assertEquals(82000, $line->msp, 'frozen from the item');
        $this->assertSame('No approval needed', $v->route_summary);
        $this->assertEquals(176000, $v->total_net);
    }

    public function test_the_route_follows_bands_and_msp(): void
    {
        $v = $this->start();

        // 22% is in the RM band; light source at 22% = 46,800, below MSP 48,000 by 2.5% (within the RM's 5%)
        $this->save($v, [['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 12], ['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 22]]);
        $v->refresh();
        $this->assertSame('RM · Final: RM', $v->route_summary);
        $this->assertSame(1, $v->lines_below_msp);

        // 28% on the light source: 43,200, 10% below MSP: the NSM too
        $this->save($v, [['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 28]]);
        $this->assertSame('RM → NSM · Final: NSM', $v->refresh()->route_summary);

        // above 30%: Sales Support
        $this->save($v, [['item_code' => 'RW-T30', 'quantity' => 1, 'discount_percent' => 31]]);
        $this->assertSame('RM → Sales Support → NSM · Final: NSM', $v->refresh()->route_summary);
    }

    public function test_lines_below_msp_need_a_reason(): void
    {
        $v = $this->start();
        $this->save($v, [['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 22]]);

        $this->as($this->exec)->get("/quotations/{$v->id}")->assertInertia(fn (Assert $p) => $p->where('version.missingMspReasons', [0]));

        $this->save($v, [['item_code' => 'RW-LS', 'quantity' => 1, 'discount_percent' => 22, 'msp_reason' => 'Matching Storz quote']]);
        $this->as($this->exec)->get("/quotations/{$v->id}")->assertInertia(fn (Assert $p) => $p->where('version.missingMspReasons', []));
    }

    public function test_a_principal_without_bands_cannot_route_a_discount(): void
    {
        $o = $this->opportunity($this->rwOpp->account, 'BK');
        $v = $this->start('DQ', $o);

        $this->save($v, [['item_code' => 'BK-5000', 'quantity' => 1, 'discount_percent' => 0]]);
        $this->assertSame('No approval needed', $v->refresh()->route_summary);

        $this->save($v, [['item_code' => 'BK-5000', 'quantity' => 1, 'discount_percent' => 5]]);
        $v->refresh();
        $this->assertSame('Cannot be routed', $v->route_summary);
        $this->assertStringStartsWith('Discount bands for this principal are not set up yet', $v->blocked_reason);

        $this->artisan('crm:set-discount-bands', ['principal' => 'BK', '--band' => ['10:none', ':RM']])->assertSuccessful();
        $this->save($v, [['item_code' => 'BK-5000', 'quantity' => 1, 'discount_percent' => 5]]);
        $this->assertSame('No approval needed', $v->refresh()->route_summary);
    }

    public function test_items_of_another_principal_or_twice_are_refused(): void
    {
        $v = $this->start();

        $this->save($v, [['item_code' => 'BK-5000', 'quantity' => 1, 'discount_percent' => 0]])
            ->assertSessionHasErrors(['lines.0.item_code' => 'This item is not a Richard Wolf item.']);
        $this->save($v, [['item_code' => 'NOPE', 'quantity' => 1, 'discount_percent' => 0]])
            ->assertSessionHasErrors(['lines.0.item_code' => 'This item is not in the item list.']);
        $this->save($v, [['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 0], ['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 0]])
            ->assertSessionHasErrors('lines.1.item_code');
    }

    public function test_a_budgetary_quote_is_at_mrp(): void
    {
        $v = $this->start('BQ');
        $this->assertSame('Budgetary Quote', $v->categoryLabel());

        $this->save($v, [['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 20]]);
        $this->assertEquals(0, $v->lines()->sole()->discount_percent);
        $this->assertEquals(100000, $v->refresh()->total_net);
    }

    public function test_one_draft_at_a_time_and_no_pi_without_an_approved_discounted_quote(): void
    {
        $this->start('BQ');
        $this->as($this->exec)->post("/opportunities/{$this->rwOpp->id}/quotations", ['category' => 'DQ'])
            ->assertSessionHasErrors(['category' => 'This opportunity already has a version in progress. Finish it first.']);

        QuoteVersion::query()->update(['status' => 'ISSUED']);
        $this->as($this->exec)->post("/opportunities/{$this->rwOpp->id}/quotations", ['category' => 'PI'])
            ->assertSessionHasErrors(['category' => 'A Proforma Invoice needs an approved Discounted Quote before it.']);
    }

    public function test_a_new_version_copies_lines_with_their_frozen_prices(): void
    {
        $v1 = $this->start();
        $this->save($v1, [['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 10]]);
        $v1->update(['status' => 'APPROVED']);

        SapItem::where('item_code', 'RW-4K')->update(['mrp' => 120000]); // price list changed since

        $v2 = $this->start('DQ');
        $this->assertSame(2, $v2->version);
        $this->assertSame(2, $v2->dq_sequence);
        $this->assertEquals(100000, $v2->lines()->sole()->mrp, 'frozen on the version');

        // the earlier version can no longer be changed
        $this->save($v1, [['item_code' => 'RW-4K', 'quantity' => 5, 'discount_percent' => 0]])->assertSessionHasErrors('lines');
    }

    public function test_msp_cost_and_margin_reach_only_the_roles_that_may_see_them(): void
    {
        $v = $this->start();
        $this->save($v, [['item_code' => 'RW-4K', 'quantity' => 1, 'discount_percent' => 12]]);

        $this->as($this->exec)->get("/quotations/{$v->id}")->assertInertia(fn (Assert $p) => $p
            ->where('version.lines.0.msp', 82000)
            ->where('version.lines.0.marginPercent', null)
            ->where('seesMargin', false));

        $this->as($this->nsm)->get("/quotations/{$v->id}")->assertInertia(fn (Assert $p) => $p
            ->where('version.lines.0.msp', 82000)
            ->where('version.lines.0.marginPercent', 30.7)); // (88,000 - 61,000) / 88,000

        $marketing = User::factory()->role(Role::Marketing)->create();
        $this->as($marketing)->get("/quotations/{$v->id}")->assertInertia(fn (Assert $p) => $p
            ->where('version.lines.0.msp', null)
            ->where('version.lines.0.belowMspPercent', null)
            ->where('version.belowMsp', null)
            ->where('seesMsp', false));
        $this->as($marketing)->getJson("/quotations/{$v->id}/items?q=4K")->assertJsonPath('0.msp', null);

        // cost never leaves the server for anyone
        $this->as($this->nsm)->get("/quotations/{$v->id}")->assertDontSee('61000');
        $this->as($this->exec)->getJson("/quotations/{$v->id}/items")->assertJsonMissingPath('0.cost');
    }

    public function test_item_picker_lists_the_principals_items(): void
    {
        $v = $this->start();

        $this->as($this->exec)->getJson("/quotations/{$v->id}/items?q=telescope")
            ->assertJsonCount(1)
            ->assertJsonPath('0.itemCode', 'RW-T30')
            ->assertJsonPath('0.mrp', 40000);
        $this->as($this->exec)->getJson("/quotations/{$v->id}/items")->assertJsonCount(4);
    }

    public function test_access(): void
    {
        $v = $this->start();
        $admin = User::factory()->role(Role::Admin)->create();
        $this->as($admin)->put("/quotations/{$v->id}", ['lines' => []])->assertForbidden();
        $this->as($admin)->post("/opportunities/{$this->rwOpp->id}/quotations", ['category' => 'BQ'])->assertForbidden();

        $outsider = User::factory()->role(Role::Exec)->create();
        $this->as($outsider)->get("/quotations/{$v->id}")->assertNotFound();
        $this->as($outsider)->getJson("/quotations/{$v->id}/items")->assertNotFound();

        $this->as($this->exec)->get('/quotations')->assertInertia(fn (Assert $p) => $p
            ->where('versions.data.0.number', $v->quote_no)
            ->where('versions.data.0.status', 'Draft'));
        $this->as($this->exec)->get("/opportunities/{$this->rwOpp->id}")->assertInertia(fn (Assert $p) => $p
            ->where('quotes.0.label', "{$v->quote_no} v1")
            ->where('newQuoteCategories', []));
    }

    public function test_item_import_checks_every_row(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'items').'.csv';
        file_put_contents($file, "item_code,name,part_number,principal,product,mrp,msp,cost,ultrasound\nX1,Thing,,NOBODY,,100,,,\nX2,Thing,,RW,,0,,,\nX3,Thing,,RW,,100,120,,\n");

        $this->artisan('crm:import-items', ['file' => $file, '--apply' => true])
            ->expectsOutput('3 row(s) need fixing. Nothing was imported.')
            ->expectsOutput('  Line 2: unknown principal "NOBODY".')
            ->expectsOutput('  Line 3: MRP must be a number above 0.')
            ->expectsOutput('  Line 4: MSP cannot be above MRP.')
            ->assertFailed();
        $this->assertNull(SapItem::find('X1'));
    }

    public function test_discount_band_command_checks_its_input(): void
    {
        $this->artisan('crm:set-discount-bands', ['principal' => 'NOPE', '--band' => ['10:none']])->assertFailed();
        $this->artisan('crm:set-discount-bands', ['principal' => 'EMS', '--band' => [':none', '20:RM']])
            ->expectsOutput('Only the last band may have no upper limit.')->assertFailed();
        $this->artisan('crm:set-discount-bands', ['principal' => 'EMS', '--band' => ['20:none', '10:RM']])
            ->expectsOutput('Band limits must go up, between 0 and 100.')->assertFailed();
        $this->artisan('crm:set-discount-bands', ['principal' => 'EMS', '--band' => ['10:boss']])->assertFailed();
        // the NSM is not a band approver: a discount routed "to the NSM" by band would have no approval step
        $this->artisan('crm:set-discount-bands', ['principal' => 'EMS', '--band' => ['12:none', '25:RM', ':NSM']])->assertFailed();
        $this->artisan('crm:set-discount-bands', ['principal' => 'EMS', '--band' => ['12:none', '25:RM', ':SUPPORT']])
            ->expectsOutput('EMS: up to 12% → Sales Exec; up to 25% → Regional Manager; above → Sales Support')
            ->assertSuccessful();
    }
}
