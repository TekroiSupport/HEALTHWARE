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
use App\Sap\SapSales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class SapReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $finance;

    private SapSales $sap;

    private Account $sunrise;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        Principal::where('code', 'RW')->update(['sap_firm_code' => 15]);
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'sap_slp_code' => 170]);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand', 'sap_slp_code' => 173]);
        $this->exec->clusters()->attach($hyd);
        User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Ravi']);   // no SAP code
        $this->finance = User::factory()->role(Role::Finance)->create();
        $this->sunrise = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad',
            'cluster_id' => $hyd->id, 'owner_id' => $this->exec->id, 'sap_card_code' => 'C07185']);

        $this->sap = new class extends SapSales
        {
            public bool $down = false;

            public array $asked = [];

            private function data(string $kind): array
            {
                $l = fn ($doc, $date, $item, $name, $qty, $net, $cost, $slp = 173, $card = 'C07185') => ['docNum' => $doc, 'date' => $date, 'card' => $card, 'customer' => 'Sunrise',
                    'item' => $item, 'name' => $name, 'firm' => 15, 'slp' => $slp, 'quantity' => $qty, 'net' => $net, 'cost' => $cost];

                return match ($kind) {
                    'billed' => [$l(741, '2026-12-02', 'HWPL21886', 'Telescope 30°', 1, 21303.0, 17238.1), $l(741, '2026-12-02', 'HWPL21506', 'Light cable', 2, 10000.0, null),
                        $l(745, '2026-12-05', 'HWPL21886', 'Telescope 30°', 1, 20000.0, 15000.0, 999, 'C09999')],
                    'credited' => [$l(12, '2026-12-08', 'HWPL21506', 'Light cable', 1, 5000.0, null)],
                    'booked' => [$l(500, '2026-12-01', 'HWPL21886', 'Telescope 30°', 3, 63000.0, null)],
                };
            }

            public function lines(string $kind, string $from, string $to, ?array $slpCodes, ?array $firms, int $limit = 5000): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }
                $this->asked[$kind] = [$slpCodes, $firms];

                return array_values(array_filter($this->data($kind), fn ($l) => ($slpCodes === null || in_array($l['slp'], $slpCodes, true)) && ($firms === null || in_array($l['firm'], $firms, true))));
            }

            public function byItem(string $kind, string $from, string $to, ?array $slpCodes, ?array $firms, ?array $cards = null): array
            {
                $out = [];
                foreach ($this->lines($kind, $from, $to, $slpCodes, $firms) as $l) {
                    if ($cards !== null && ! in_array($l['card'], $cards, true)) {
                        continue;
                    }
                    $k = $l['item'].($cards !== null ? $l['card'] : '');
                    $out[$k] ??= ['item' => $l['item'], 'name' => $l['name'], 'card' => $cards !== null ? $l['card'] : null, 'quantity' => 0.0, 'value' => 0.0];
                    $out[$k]['quantity'] += $l['quantity'];
                    $out[$k]['value'] += $l['net'];
                }

                return array_values($out);
            }

            public function openInvoices(?array $cards): array
            {
                $this->asked['ar'] = $cards;
                $all = [['card' => 'C07185', 'customer' => 'Sunrise', 'docNum' => 700, 'due' => '2026-08-01', 'balance' => 50000.0],
                    ['card' => 'C07185', 'customer' => 'Sunrise', 'docNum' => 741, 'due' => '2026-12-30', 'balance' => 25000.0],
                    ['card' => 'C09999', 'customer' => 'Elsewhere', 'docNum' => 745, 'due' => '2026-11-30', 'balance' => 10000.0]];

                return array_values(array_filter($all, fn ($i) => $cards === null || in_array($i['card'], $cards, true)));
            }

            public function equipment(?array $cards, int $limit = 5000): array
            {
                $all = [['card' => 'C07185', 'customer' => 'Sunrise', 'item' => 'HWPL20354', 'name' => 'Telescope', 'serial' => '1631422', 'delivered' => '2023-12-15', 'installed' => true,
                    'warrantyEnd' => '2026-12-20', 'contract' => 4, 'contractEnd' => '2027-06-30', 'endUser' => 'Sunrise'],
                    ['card' => 'C09999', 'customer' => 'Elsewhere', 'item' => 'HWPL1', 'name' => 'Laser', 'serial' => 'L-1', 'delivered' => '2025-01-01', 'installed' => false,
                        'warrantyEnd' => null, 'contract' => null, 'contractEnd' => '2026-12-31', 'endUser' => 'Ruban Hospital']];

                return array_values(array_filter($all, fn ($e) => $cards === null || in_array($e['card'], $cards, true)));
            }
        };
        $this->app->instance(SapSales::class, $this->sap);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_sales_by_model_combines_sap_and_the_crm(): void
    {
        $o = Opportunity::forceCreate(['company' => 'HWPL', 'title' => 'Towers', 'account_id' => $this->sunrise->id, 'principal_id' => Principal::where('code', 'RW')->value('id'),
            'stage' => 'D', 'expected_value' => 100000, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        $v = QuoteVersion::create(['opportunity_id' => $o->id, 'quote_no' => 'QT-9', 'version' => 1, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 42000]);
        $v->lines()->create(['item_code' => 'HWPL21886', 'name' => 'Telescope 30°', 'quantity' => 2, 'mrp' => 25000, 'discount_percent' => 16, 'net_unit' => 21000, 'net_total' => 42000]);

        $this->as($this->exec)->get('/reports/R03?period=2026-12')->assertInertia(fn (Assert $p) => $p
            ->where('rows.0.item', 'HWPL21886')->where('rows.0.booked', 63000)->where('rows.0.billed', 21303)->where('rows.0.prospectQty', 2)->where('rows.0.prospect', 42000)
            ->where('rows.1.billed', 5000)->where('totals.billed', 26303));
        $this->assertSame([[173], null], $this->sap->asked['billed'], 'the Exec: their own sales employee');

        $this->as($this->rm)->get('/reports/R03?period=2026-12&principal='.Principal::where('code', 'RW')->value('id'));
        $this->assertSame([[170, 173], [15]], $this->sap->asked['billed'], 'the RM: the team, and RW as SAP manufacturer 15');
        $this->as($this->rm)->get('/reports/R03?period=2026-12')->assertInertia(fn (Assert $p) => $p->where('notes', fn ($n) => in_array('No SAP sales employee set for Ravi: their sales are not counted.', collect($n)->all(), true)));
        $this->as($this->nsm)->get('/reports/R03?period=2026-12');
        $this->assertNull($this->sap->asked['billed'][0], 'national: everyone');
    }

    public function test_revenue_and_gm(): void
    {
        $this->as($this->exec)->get('/reports/R04?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 3)
            ->where('rows.2.document', 'Credit note 12')->where('rows.2.net', -5000)->where('rows.0.salesPerson', 'Anand')->where('totals.net', 26303));

        $this->as($this->rm)->get('/reports/R05')->assertForbidden();
        $this->as($this->finance)->get('/reports/R05')->assertForbidden();   // national, but GM is the NSM's
        $this->as($this->nsm)->get('/reports/R05?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 3)
            ->where('rows.0.document', 'Invoice 741')->where('rows.0.revenue', 31303)->where('rows.0.cost', 17238.1)->where('rows.0.gm', 4064.9)
            ->where('rows.0.gmPercent', 19.1)->where('rows.0.uncosted', 10000)
            ->where('totals.gm', 9064.9)->where('totals.gmPercent', 21.9)->where('notes.0', '10.8% of the revenue has no cost in SAP; GM % is over the revenue that has one.'));
    }

    public function test_forecast_vs_actual(): void
    {
        DB::table('forecast_snapshots')->insert([
            ['company' => 'HWPL', 'taken_for' => '2026-12', 'taken_at' => '2026-12-01 00:05:00', 'forecast_month' => '2026-12', 'opportunity_id' => null, 'owner_id' => $this->exec->id,
                'account_id' => $this->sunrise->id, 'principal_id' => null, 'document' => 'QT-9 v1 · PI', 'item_code' => 'HWPL21886', 'item_name' => 'Telescope 30°', 'quantity' => 2, 'value' => 42000, 'status' => 'EXPECTED'],
            ['company' => 'HWPL', 'taken_for' => '2026-12', 'taken_at' => '2026-12-01 00:05:00', 'forecast_month' => '2027-01', 'opportunity_id' => null, 'owner_id' => $this->exec->id,
                'account_id' => $this->sunrise->id, 'principal_id' => null, 'document' => 'QT-9 v1 · PI', 'item_code' => 'HWPL99', 'item_name' => 'Later', 'quantity' => 1, 'value' => 1, 'status' => null],
        ]);
        $this->as($this->exec)->get('/reports/R14')->assertForbidden();   // team and national
        $this->as($this->rm)->get('/reports/R14?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)
            ->where('rows.0.forecast', 42000)->where('rows.0.actualQty', 1)->where('rows.0.actual', 21303)->where('notes.0', 'Billed against forecast: 50.7%.'));
        $this->as($this->rm)->get('/reports/R14?period=2026-11')->assertInertia(fn (Assert $p) => $p->has('rows', 0)
            ->where('notes.0', 'No forecast was frozen for this period (crm:forecast-snapshot runs on the 1st of each month).'));
    }

    public function test_receivables_installations_and_renewals_by_customer_scope(): void
    {
        $this->as($this->exec)->get('/reports/R24')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.customer', 'Sunrise (C07185)')
            ->where('rows.0.accountId', $this->sunrise->id)->where('rows.0.outstanding', 75000)->where('rows.0.b0', 25000)->where('rows.0.b4', 50000)->where('rows.0.oldest', 136));
        $this->assertSame(['C07185'], $this->sap->asked['ar']);
        $this->as($this->nsm)->get('/reports/R24')->assertInertia(fn (Assert $p) => $p->has('rows', 2)->where('totals.outstanding', 85000));
        $this->assertNull($this->sap->asked['ar'], 'national: every SAP customer');

        $this->as($this->exec)->get('/reports/R26')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.age', 3)->where('rows.0.installed', 'Yes')->where('rows.0.endUser', null));
        $this->as($this->nsm)->get('/reports/R26')->assertInertia(fn (Assert $p) => $p->has('rows', 2)->where('rows.1.endUser', 'Ruban Hospital')
            ->where('notes', ['1 unit has no warranty end date in SAP.']));
        $this->as($this->nsm)->get('/reports/R27?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 2)
            ->where('rows.0.what', 'Warranty')->where('rows.0.daysLeft', 5)->where('rows.1.what', 'AMC')->where('rows.1.ends', '2026-12-31'));
    }

    public function test_sap_down(): void
    {
        $this->sap->down = true;
        $this->as($this->exec)->get('/reports/R04?period=2026-12')->assertOk()->assertInertia(fn (Assert $p) => $p->has('rows', 0)
            ->where('notes', ['SAP could not be read just now: try again in a few minutes.']));
        $this->as($this->exec)->get('/reports/R04/excel?period=2026-12')->assertOk();
    }
}
