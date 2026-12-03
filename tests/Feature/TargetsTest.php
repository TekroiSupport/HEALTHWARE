<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Sap\SapCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Fakes\FakeSapCatalog;
use Tests\TestCase;

class TargetsTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execWest;

    private User $finance;

    private FakeSapCatalog $sap;

    private Principal $rw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        Principal::seedDefaults();
        Principal::where('code', 'RW')->update(['sap_firm_code' => 15]);
        Principal::where('code', 'WELLEAD')->update(['sap_firm_code' => 28]);
        $this->rw = Principal::where('code', 'RW')->sole();

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rm->regions()->attach(Region::create(['name' => 'South']));
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao', 'sap_slp_code' => 173]);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execWest = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id, 'name' => 'Sneha Patil']);
        $this->finance = User::factory()->role(Role::Finance)->create();

        // as SAP answered for sales employee 173 (achievement rows by manufacturer)
        $this->sap = new class extends FakeSapCatalog
        {
            public array $asked = [];

            public bool $down = false;

            public function achievement(array $slpCodes, string $from, string $to): array
            {
                if ($this->down) {
                    throw new RuntimeException('timeout');
                }
                $this->asked = [$slpCodes, $from, $to];

                return [
                    ['slp' => 173, 'firm' => 15, 'kind' => 'billed', 'value' => 1000000.0, 'quantity' => 12.0],
                    ['slp' => 173, 'firm' => 15, 'kind' => 'credited', 'value' => 100000.0, 'quantity' => 1.0],
                    ['slp' => 173, 'firm' => 15, 'kind' => 'booked', 'value' => 1500000.0, 'quantity' => 15.0],
                    ['slp' => 173, 'firm' => 11, 'kind' => 'billed', 'value' => 50000.0, 'quantity' => 1.0],   // "Others": no CRM principal
                ];
            }
        };
        $this->app->instance(SapCatalog::class, $this->sap);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function setTargets(User $who, User $exec, string $month, array $data): TestResponse
    {
        return $this->as($who)->put("/targets/{$exec->id}/{$month}", $data);
    }

    public function test_the_rm_sets_targets_and_the_exec_reads_them(): void
    {
        $data = ['value' => 1200000, 'principals' => [['principal_id' => $this->rw->id, 'value' => 1000000, 'quantity' => 10]]];

        $this->setTargets($this->exec, $this->exec, '2026-12', $data)->assertSessionHasErrors(['month' => 'Only the Regional Manager or the NSM sets targets.']);
        $this->setTargets($this->rm, $this->execWest, '2026-12', $data)->assertNotFound();   // not their team
        $this->setTargets($this->rm, $this->exec, '2026-12', $data)->assertSessionHasNoErrors();

        $this->as($this->exec)->get('/targets?period=2026-12')->assertInertia(fn (Assert $p) => $p->component('Targets/Index')
            ->where('canSet', false)->has('board.rows', 1)
            ->where('board.rows.0.target', 1200000)
            ->where('board.rows.0.billed', 950000)       // 1,000,000 billed − 100,000 credited + 50,000 other
            ->where('board.rows.0.booked', 1500000)
            ->where('board.rows.0.percent', 79.2)
            ->where('board.rows.0.principals.0.principal', 'Richard Wolf')
            ->where('board.rows.0.principals.0.targetValue', 1000000)->where('board.rows.0.principals.0.targetQty', 10)
            ->where('board.rows.0.principals.0.billed', 900000)->where('board.rows.0.principals.0.billedQty', 11)
            ->where('board.rows.0.principals.1.principal', 'Other'));
        $this->assertSame([[173], '2026-12-01', '2026-12-31'], $this->sap->asked);
    }

    public function test_periods_add_up_months_and_the_rm_and_nsm_see_their_teams(): void
    {
        $this->setTargets($this->rm, $this->exec, '2026-12', ['value' => 1000000, 'copy_to_year_end' => true])->assertSessionHasNoErrors();
        $this->assertSame(['2026-12', '2027-01', '2027-02', '2027-03'], DB::table('targets')->orderBy('month')->pluck('month')->all());

        $this->as($this->rm)->get('/targets?period=2026-Q4')->assertInertia(fn (Assert $p) => $p->where('periodLabel', 'Q4 Jan 2027 – Mar 2027')
            ->where('board.rows.0.target', 3000000)->where('canSet', true));
        $this->assertSame(['2027-01-01', '2027-03-31'], array_slice($this->sap->asked, 1));
        $this->as($this->rm)->get('/targets?period=FY2026')->assertInertia(fn (Assert $p) => $p->where('board.totals.target', 4000000)->has('board.rows', 1));
        $this->as($this->nsm)->get('/targets?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('board.rows', 2)
            ->where('board.unlinked', ['Sneha Patil']));
    }

    public function test_each_change_is_logged_and_finance_locks_ended_months(): void
    {
        $this->setTargets($this->rm, $this->exec, '2026-11', ['value' => 500000]);
        $this->setTargets($this->nsm, $this->exec, '2026-11', ['value' => 600000]);
        $this->as($this->rm)->get("/targets/{$this->exec->id}/2026-11")->assertInertia(fn (Assert $p) => $p->component('Targets/Edit')
            ->where('value', 600000)->has('history', 2)->where('history.0.from', 500000)->where('history.0.to', 600000));

        $this->as($this->rm)->post('/targets/lock', ['month' => '2026-11'])->assertForbidden();
        $this->as($this->finance)->post('/targets/lock', ['month' => '2026-12'])->assertSessionHasErrors(['month' => 'Only a month that has ended can be locked.']);
        $this->as($this->finance)->post('/targets/lock', ['month' => '2026-11'])->assertSessionHasNoErrors();
        $this->as($this->finance)->post('/targets/lock', ['month' => '2026-11'])->assertSessionHasErrors(['month' => 'This month is locked already.']);

        $this->setTargets($this->nsm, $this->exec, '2026-11', ['value' => 700000])->assertSessionHasErrors(['month' => 'Finance has locked this month: its targets cannot change.']);
        $this->assertSame(600000.0, (float) DB::table('targets')->whereNull('principal_id')->value('value'));
        $this->as($this->finance)->get('/targets?period=2026-11')->assertInertia(fn (Assert $p) => $p->where('locked', true)->where('canLock', true));
    }

    public function test_targets_show_without_sap_and_say_why(): void
    {
        $this->setTargets($this->rm, $this->exec, '2026-12', ['value' => 1000000]);
        $this->sap->down = true;
        $this->as($this->exec)->get('/targets')->assertInertia(fn (Assert $p) => $p
            ->where('board.sapError', 'SAP could not be read just now: achievement is not shown.')
            ->where('board.rows.0.target', 1000000)->where('board.rows.0.billed', 0));
        $this->as($this->exec)->get('/targets?period=nonsense')->assertInertia(fn (Assert $p) => $p->where('period', '2026-12'));
    }
}
