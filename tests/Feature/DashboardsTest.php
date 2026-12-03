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
use App\Sap\SapSales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Fakes\FakeSapCatalog;
use Tests\TestCase;

class DashboardsTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private FakeSapCatalog $catalog;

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
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand', 'sap_slp_code' => 173]);
        $this->exec->clusters()->attach($hyd);
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad',
            'cluster_id' => $hyd->id, 'owner_id' => $this->exec->id, 'sap_card_code' => 'C07185']);
        $rw = Principal::where('code', 'RW')->value('id');
        foreach ([['A', 100000], ['D', 1000000], ['C2', 18000000]] as [$stage, $value]) {
            Opportunity::forceCreate(['company' => 'HWPL', 'title' => "Opp {$stage}", 'account_id' => $account->id, 'principal_id' => $rw, 'stage' => $stage,
                'pipeline' => strlen($stage) === 2 ? 'robotic' : 'standard', 'expected_value' => $value, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        }
        QuoteVersion::create(['opportunity_id' => Opportunity::where('stage', 'D')->value('id'), 'quote_no' => 'QT-1', 'version' => 2, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 900000]);
        DB::table('targets')->insert(['user_id' => $this->exec->id, 'month' => '2026-12', 'principal_id' => null, 'value' => 2000000, 'quantity' => null, 'set_by' => $this->rm->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('targets')->insert(['user_id' => $this->exec->id, 'month' => '2026-12', 'principal_id' => $rw, 'value' => 1500000, 'quantity' => 10, 'set_by' => $this->rm->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->catalog = new class extends FakeSapCatalog
        {
            public bool $down = false;

            public function achievement(array $slpCodes, string $from, string $to): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }

                return [['slp' => 173, 'firm' => 15, 'kind' => 'billed', 'value' => 500000.0, 'quantity' => 3.0], ['slp' => 173, 'firm' => 15, 'kind' => 'booked', 'value' => 800000.0, 'quantity' => 5.0]];
            }

            public function configured(): bool
            {
                return true;
            }
        };
        $this->app->instance(SapCatalog::class, $this->catalog);
        $this->app->instance(SapSales::class, new class extends SapSales
        {
            public function openInvoices(?array $cards): array
            {
                return [['card' => 'C07185', 'customer' => 'Sunrise', 'docNum' => 700, 'due' => '2026-08-01', 'balance' => 50000.0],
                    ['card' => 'C07185', 'customer' => 'Sunrise', 'docNum' => 741, 'due' => '2026-12-30', 'balance' => 25000.0]];
            }

            public function lines(string $kind, string $from, string $to, ?array $slpCodes, ?array $firms, int $limit = 5000): array
            {
                return $kind === 'billed' ? [['docNum' => 1, 'date' => '2026-12-02', 'card' => 'C07185', 'customer' => 'Sunrise', 'item' => 'X', 'name' => 'X', 'firm' => 15, 'slp' => 173,
                    'quantity' => 1.0, 'net' => 100000.0, 'cost' => 75000.0]] : [];
            }
        });
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_the_exec_dashboard(): void
    {
        $this->as($this->exec)->get('/')->assertInertia(fn (Assert $p) => $p->component('Home')->where('dashboard', 'exec')->where('period', '2026-12')
            ->where('crm.pipeline.standard.0.count', 1)->where('crm.pipeline.standard.3.value', 1000000)->where('crm.pipeline.robotic.1.count', 1)
            ->where('crm.pipeline.weighted', 10000 + 700000 + 4500000)->where('crm.quotes.count', 1)->where('crm.openPi', 900000)
            ->missing('sap')   // SAP comes after the page
            ->loadDeferredProps('sap', fn (Assert $d) => $d->where('sap.totals.target', 2000000)->where('sap.totals.billed', 500000)->where('sap.totals.booked', 800000)
                ->where('sap.drill.0.name', 'Richard Wolf')->where('sap.drill.0.target', 1500000)->where('sap.drill.0.billed', 500000)
                ->where('sap.ar.outstanding', 75000)->where('sap.ar.overdue', 50000)->where('sap.gmPercent', null)));
    }

    public function test_rm_and_nsm_drill_and_gm_for_the_nsm_only(): void
    {
        $this->as($this->rm)->get('/')->assertInertia(fn (Assert $p) => $p->where('dashboard', 'rm')
            ->loadDeferredProps('sap', fn (Assert $d) => $d->where('sap.drill.0.name', 'Anand')->where('sap.drill.0.children.0.name', 'Richard Wolf')->where('sap.drill.0.percent', 25)));
        $this->as($this->nsm)->get('/?period=FY2026')->assertInertia(fn (Assert $p) => $p->where('dashboard', 'nsm')->where('period', 'FY2026')
            ->loadDeferredProps('sap', fn (Assert $d) => $d->where('sap.drill.0.name', "Meera's team")->where('sap.drill.0.children.0.name', 'Anand')->where('sap.gmPercent', 25)));
        $this->as(User::factory()->role(Role::Finance)->create())->get('/')->assertInertia(fn (Assert $p) => $p->where('dashboard', 'nsm')
            ->loadDeferredProps('sap', fn (Assert $d) => $d->where('sap.gmPercent', null)));
        $this->as(User::factory()->role(Role::Admin)->create())->get('/')->assertInertia(fn (Assert $p) => $p->where('dashboard', null)->where('crm', null));
        $this->as(User::factory()->role(Role::ClinicalApps)->create(['manager_id' => $this->rm->id]))->get('/')->assertInertia(fn (Assert $p) => $p->where('dashboard', null));
        $this->as($this->exec)->get('/?period=nonsense')->assertInertia(fn (Assert $p) => $p->where('period', '2026-12'));
    }

    public function test_sap_down_shows_the_targets_and_says_so(): void
    {
        $this->catalog->down = true;
        $this->as($this->exec)->get('/')->assertInertia(fn (Assert $p) => $p->loadDeferredProps('sap', fn (Assert $d) => $d
            ->where('sap.totals.target', 2000000)->where('sap.sapError', 'SAP could not be read just now: achievement is not shown.')));
    }
}
