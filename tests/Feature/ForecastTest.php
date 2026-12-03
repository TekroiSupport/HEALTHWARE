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
use App\Models\User;
use App\Sap\SapCatalog;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeSapCatalog;
use Tests\TestCase;

class ForecastTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execPune;

    private User $purchase;

    private Opportunity $opp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id]);
        $this->execPune->clusters()->attach($pune);
        $this->purchase = User::factory()->role(Role::Purchase)->create();

        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'state' => 'TS', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $this->opp = $this->opportunity($this->exec, $account);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function opportunity(User $owner, Account $account): Opportunity
    {
        return app(Opportunities::class)->create($owner, [
            'title' => 'Logic 4K tower', 'account_id' => $account->id, 'contact_name' => 'Dr. X',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'direct',
            'expected_value' => 1000000, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Tower', 'quantity' => 1, 'unit_value' => 1000000]]);
    }

    /**
     * A quotation version with lines [item, quantity, net total].
     *
     * @param  list<array{0: string, 1: float, 2: float}>  $lines
     */
    private function version(Opportunity $o, string $category, string $status, array $lines, ?string $validUntil = null): QuoteVersion
    {
        $n = QuoteVersion::where('opportunity_id', $o->id)->max('version') + 1;
        $v = QuoteVersion::create(['opportunity_id' => $o->id, 'quote_no' => 'QT-'.(1000 + $o->id), 'version' => $n, 'category' => $category, 'status' => $status, 'valid_until' => $validUntil]);
        foreach ($lines as $i => [$item, $qty, $net]) {
            $v->lines()->create(['item_code' => $item, 'name' => "Item {$item}", 'quantity' => $qty, 'mrp' => $net / $qty, 'discount_percent' => 0, 'net_unit' => $net / $qty, 'net_total' => $net, 'sort' => $i]);
        }

        return $v;
    }

    private function set(User $who, string $item, string $status, ?string $reason = null, ?Opportunity $o = null): TestResponse
    {
        return $this->as($who)->post('/forecast/status', ['opportunity_id' => ($o ?? $this->opp)->id, 'item_code' => $item, 'status' => $status, 'reason' => $reason]);
    }

    public function test_lines_come_from_the_most_advanced_live_document(): void
    {
        $this->version($this->opp, 'BQ', 'ISSUED', [['RW-4K', 1, 100000]]);
        $this->as($this->exec)->get('/forecast')->assertInertia(fn (Assert $p) => $p->component('Forecast/Index')
            ->has('lines', 1)->where('lines.0.month', '2027-02')->where('lines.0.document', 'QT-'.(1000 + $this->opp->id).' v1 · BQ'));

        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 1, 90000], ['RW-LS', 2, 60000]]);
        $this->version($this->opp, 'DQ', 'PENDING', [['RW-4K', 3, 1]]);   // not live
        $this->as($this->exec)->get('/forecast')->assertInertia(fn (Assert $p) => $p
            ->has('lines', 2)->where('lines.0.month', '2027-01')->where('lines.0.value', 90000)
            ->where('summary.1.month', '2027-01')->where('summary.1.none', 150000)->where('opportunities', 1));

        $this->version($this->opp, 'PI', 'APPROVED', [['RW-4K', 1, 88000]]);
        $this->as($this->exec)->get('/forecast')->assertInertia(fn (Assert $p) => $p->has('lines', 1)->where('lines.0.month', '2026-12'));

        // a closed opportunity leaves the forecast
        $this->opp->forceFill(['stage' => 'E'])->save();
        $this->as($this->exec)->get('/forecast')->assertInertia(fn (Assert $p) => $p->has('lines', 0));
    }

    public function test_the_exec_sets_statuses_and_commit_follows(): void
    {
        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 1, 90000], ['RW-LS', 2, 60000], ['RW-T30', 1, 40000]]);

        $this->set($this->exec, 'RW-4K', 'EXPECTED')->assertSessionHasNoErrors();
        $this->set($this->exec, 'RW-LS', 'NOT_EXPECTED')->assertSessionHasNoErrors();
        $this->set($this->exec, 'RW-T30', 'DEFERRED')->assertSessionHasNoErrors();
        $this->set($this->exec, 'NOPE', 'EXPECTED')->assertSessionHasErrors(['item_code' => "That item is not on the opportunity's forecast document."]);
        $this->set($this->exec, 'RW-4K', 'MAYBE')->assertSessionHasErrors('status');

        $this->as($this->exec)->get('/forecast')->assertInertia(fn (Assert $p) => $p
            ->where('totals.commit', 90000)->where('totals.bestCase', 150000)->where('totals.byStatus.DEFERRED', 40000)
            ->where('lines.0.access', 'set'));

        // a newer version keeps the statuses of the same items
        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 2, 170000]]);
        $this->as($this->exec)->get('/forecast')->assertInertia(fn (Assert $p) => $p->has('lines', 1)->where('lines.0.status', 'EXPECTED')->where('totals.commit', 170000));
    }

    public function test_the_rm_overrides_with_a_reason_and_it_is_logged(): void
    {
        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 1, 90000]]);
        $this->set($this->exec, 'RW-4K', 'EXPECTED');

        $this->set($this->rm, 'RW-4K', 'NOT_EXPECTED')->assertSessionHasErrors(['reason' => "Say why you are changing the Sales Exec's status."]);
        $this->set($this->rm, 'RW-4K', 'NOT_EXPECTED', 'Budget moved to next year')->assertSessionHasNoErrors();

        $row = DB::table('forecast_statuses')->sole();
        $this->assertSame(['NOT_EXPECTED', 1], [$row->status, (int) $row->overridden]);
        $events = DB::table('forecast_status_events')->orderBy('id')->get();
        $this->assertSame([[null, 'EXPECTED', 0, null], ['EXPECTED', 'NOT_EXPECTED', 1, 'Budget moved to next year']],
            $events->map(fn ($e) => [$e->from_status, $e->to_status, (int) $e->override, $e->reason])->all());
        $this->as($this->rm)->get('/forecast?who=team')->assertInertia(fn (Assert $p) => $p->where('lines.0.access', 'override')->where('lines.0.overridden', true));

        // others may not
        $this->set($this->execPune, 'RW-4K', 'LIKELY')->assertNotFound();
        $this->set($this->purchase, 'RW-4K', 'LIKELY')->assertForbidden();
        $this->set(User::factory()->role(Role::Admin)->create(), 'RW-4K', 'LIKELY')->assertForbidden();
    }

    public function test_stage_d_needs_a_status_on_every_line(): void
    {
        $this->opp->forceFill(['stage' => 'C'])->save();
        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 1, 90000], ['RW-LS', 1, 30000]], '2026-12-31');
        $this->set($this->exec, 'RW-4K', 'EXPECTED');

        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/move", ['stage' => 'D'])->assertSessionHasErrors('stage');
        $this->set($this->exec, 'RW-LS', 'LIKELY');
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/move", ['stage' => 'D'])->assertSessionHasNoErrors();
        $this->assertSame('D', $this->opp->refresh()->stage->value);

        $this->as($this->exec)->get("/opportunities/{$this->opp->id}")->assertInertia(fn (Assert $p) => $p
            ->where('forecast.month', 'Jan 2027')->has('forecast.lines', 2)->where('forecast.totals.commit', 120000));
    }

    public function test_who_sees_which_forecast(): void
    {
        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 1, 90000]]);
        $this->as($this->execPune)->get('/forecast')->assertInertia(fn (Assert $p) => $p->has('lines', 0)->where('whoChoices', ['mine']));
        $this->as($this->rm)->get('/forecast')->assertInertia(fn (Assert $p) => $p->where('who', 'team')->has('lines', 1));
        $this->as($this->rm)->get('/forecast?who=mine')->assertInertia(fn (Assert $p) => $p->has('lines', 0));
        $this->as($this->nsm)->get('/forecast')->assertInertia(fn (Assert $p) => $p->where('who', 'all')->where('whoChoices', ['all', 'mine'])->has('lines', 1));
    }

    public function test_principal_order_forecast_nets_stock_and_open_orders_for_purchase(): void
    {
        $this->version($this->opp, 'DQ', 'ISSUED', [['RW-4K', 3, 270000], ['RW-LS', 2, 60000]]);
        $this->set($this->exec, 'RW-4K', 'EXPECTED');
        $this->set($this->exec, 'RW-LS', 'NOT_EXPECTED');

        $sap = new class extends FakeSapCatalog
        {
            public array $asked = [];

            public function stockAndOrders(array $items, array $warehouses): array
            {
                $this->asked = $warehouses;

                return ['RW-4K' => ['available' => 1.0, 'onOrder' => 1.0]];
            }
        };
        $this->app->instance(SapCatalog::class, $sap);

        $this->as($this->purchase)->get('/forecast?tab=principal')->assertInertia(fn (Assert $p) => $p
            ->where('principals.0.principal', 'Richard Wolf')->where('principals.0.netting', true)
            ->where('principals.0.items.0.itemCode', 'RW-4K')
            ->where('principals.0.items.0.commitQty', 3)->where('principals.0.items.0.months.1.commitQty', 3)
            ->where('principals.0.items.0.toOrder', 1)
            ->where('principals.0.items.1.itemCode', 'RW-LS')->where('principals.0.items.1.commitQty', 0)->where('principals.0.items.1.bestCaseQty', 2));
        $this->assertSame(['STK-WH', 'HO - HYD'], $sap->asked);

        // the Sales Exec sees the same forecast without stock
        $this->as($this->exec)->get('/forecast?tab=principal')->assertInertia(fn (Assert $p) => $p->where('principals.0.netting', false)->missing('principals.0.items.0.toOrder'));
    }

    public function test_the_monthly_snapshot_is_taken_once(): void
    {
        $this->version($this->opp, 'PI', 'APPROVED', [['RW-4K', 1, 88000]]);
        $this->set($this->exec, 'RW-4K', 'LIKELY');

        $this->artisan('crm:forecast-snapshot', ['--month' => '2026-12'])->expectsOutputToContain('HWPL 2026-12: saved 1 forecast lines.')->assertSuccessful();
        $this->set($this->exec, 'RW-4K', 'CANCELLED');
        $this->artisan('crm:forecast-snapshot', ['--month' => '2026-12'])->expectsOutputToContain('already taken')->assertSuccessful();

        $snap = DB::table('forecast_snapshots')->sole();
        $this->assertSame(['2026-12', '2026-12', 'LIKELY', 'RW-4K', 88000.0], [$snap->taken_for, $snap->forecast_month, $snap->status, $snap->item_code, (float) $snap->value], 'the status as it was, not as it is now');
        $this->artisan('crm:forecast-snapshot', ['--month' => '2026-13'])->assertFailed();
    }
}
