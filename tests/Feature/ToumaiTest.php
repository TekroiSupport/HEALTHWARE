<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\ToumaiInstrument;
use App\Models\ToumaiProgramme;
use App\Models\User;
use App\Services\Toumai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ToumaiTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $rm;

    private User $cae;

    private User $other;

    private ToumaiProgramme $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->cae = User::factory()->role(Role::ClinicalApps)->create(['manager_id' => $this->rm->id, 'name' => 'Ravi (CAE)']);
        $this->other = User::factory()->role(Role::Exec)->create(['manager_id' => User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id])->id]);
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Meridian Hospitals', 'classification' => 'CORPORATE', 'address' => 'Road 2', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $o = Opportunity::forceCreate(['company' => 'HWPL', 'title' => 'Toumai system', 'account_id' => $account->id, 'principal_id' => Principal::value('id'), 'pipeline' => 'robotic',
            'stage' => 'C5', 'expected_value' => 180000000, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        $this->p = app(Toumai::class)->open($o);
        $this->assertSame($this->p->id, app(Toumai::class)->open($o)->id, 'opens once');
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function site(array $data, ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->exec)->put("/toumai/{$this->p->id}/site", ['surgeons_trained' => 0, 'theatre_trained' => 0, ...$data]);
    }

    private function step(?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->exec)->post("/toumai/{$this->p->id}/step", ['note' => null]);
    }

    public function test_the_steps_r1_to_r5_in_order(): void
    {
        $this->as($this->exec)->get("/toumai/{$this->p->id}")->assertInertia(fn (Assert $p) => $p->component('Toumai/Show')
            ->where('programme.step', 'R1')->has('programme.missing', 6)->where('programme.missing.0', 'Survey: OT size and layout OK'));
        $this->step()->assertSessionHasErrors('step');

        $ok = ['OT_SPACE' => 'OK', 'POWER' => 'OK', 'NETWORK' => 'OK', 'CSSD' => 'OK', 'STORAGE' => 'OK', 'ACCESS' => 'ACTION'];
        $this->site(['survey' => $ok])->assertSessionHasNoErrors();
        $this->step()->assertSessionHasErrors(['step' => 'Missing for R1 Site survey: Survey: Access route for delivery OK.']);
        $this->site(['survey' => [...$ok, 'ACCESS' => 'OK', 'BOGUS' => 'OK']]);
        $this->assertArrayNotHasKey('BOGUS', $this->p->fresh()->survey);
        $this->step()->assertSessionHasNoErrors();

        // R2: the first case scheduled; a case cannot be logged before R3
        $this->as($this->exec)->post("/toumai/{$this->p->id}/cases", ['done_on' => '2027-01-10', 'surgeon' => 'Dr. Varma', 'procedure' => 'RARP'])
            ->assertSessionHasErrors(['done_on' => 'Cases are logged once the first case is scheduled and the survey is done (from R3).']);
        $this->step()->assertSessionHasErrors(['step' => 'Missing for R2 Case scheduling: First case date scheduled.']);
        $this->site(['survey' => [...$ok, 'ACCESS' => 'OK'], 'first_case_on' => '2027-01-20', 'committed_cases' => 8]);
        $this->step()->assertSessionHasNoErrors();

        // R3 and R4 by the engineer, once assigned
        $this->step($this->cae)->assertNotFound();
        $this->as($this->cae)->post("/toumai/{$this->p->id}/cae", ['cae_id' => $this->cae->id])->assertNotFound();
        $this->as($this->exec)->post("/toumai/{$this->p->id}/cae", ['cae_id' => $this->rm->id])->assertSessionHasErrors(['cae_id' => 'Choose a Clinical Apps engineer.']);
        $this->as($this->exec)->post("/toumai/{$this->p->id}/cae", ['cae_id' => $this->cae->id])->assertSessionHasNoErrors();
        $this->step($this->cae)->assertSessionHasErrors(['step' => 'Missing for R3 Surgeon training: Number of surgeons trained.']);
        $this->site(['survey' => [...$ok, 'ACCESS' => 'OK'], 'first_case_on' => '2027-01-20', 'surgeons_trained' => 2], $this->cae);
        $this->step($this->cae)->assertSessionHasNoErrors();
        $this->step($this->cae)->assertSessionHasErrors(['step' => 'Missing for R4 Theatre-team training: Number of theatre staff trained.']);
        $this->site(['survey' => [...$ok, 'ACCESS' => 'OK'], 'first_case_on' => '2027-01-20', 'surgeons_trained' => 2, 'theatre_trained' => 6], $this->cae);
        $this->step($this->cae)->assertSessionHasNoErrors();

        // R5: go-live after the first case
        $this->step()->assertSessionHasErrors(['step' => 'Missing for R5 Go-live: First case done and logged.']);
        $this->as($this->cae)->post("/toumai/{$this->p->id}/cases", ['done_on' => '2027-01-09', 'surgeon' => 'Dr. Varma', 'procedure' => 'Robotic prostatectomy'])->assertSessionHasNoErrors();
        $this->step()->assertSessionHasNoErrors();
        $p = $this->p->fresh();
        $this->assertSame(['LIVE', '2027-01-10'], [$p->step, $p->live_on->toDateString()]);
        $this->step()->assertSessionHasErrors('step');
        $this->as($this->rm)->get("/toumai/{$p->id}")->assertInertia(fn (Assert $x) => $x->where('programme.steps.4.status', 'Done')->where('programme.steps.2.by', 'Ravi (CAE)'));
    }

    public function test_instruments_wear_out_with_cases(): void
    {
        $this->p->update(['step' => 'R5']);
        $this->as($this->exec)->post("/toumai/{$this->p->id}/instruments", ['name' => 'Needle driver', 'serial' => 'ND-1', 'max_uses' => 2])->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/toumai/{$this->p->id}/instruments", ['name' => 'Scissors', 'max_uses' => 12])->assertSessionHasNoErrors();
        [$driver, $scissors] = ToumaiInstrument::orderBy('id')->get()->all();
        $case = fn (array $ids, string $on = '2027-01-09') => $this->as($this->exec)->post("/toumai/{$this->p->id}/cases", ['done_on' => $on, 'surgeon' => 'Dr. Varma', 'procedure' => 'RARP', 'instruments' => $ids]);

        $case([$driver->id, $scissors->id])->assertSessionHasNoErrors();
        $case([$driver->id], '2027-01-11')->assertSessionHasErrors(['done_on' => 'A case is logged once it is done: the date cannot be in the future.']);
        $case([$driver->id])->assertSessionHasNoErrors();
        $case([$driver->id])->assertSessionHasErrors(['done_on' => 'Needle driver has reached the end of its life.']);
        $case([999])->assertSessionHasErrors(['instruments' => 'Choose instruments of this site.']);

        $this->as($this->exec)->get("/toumai/{$this->p->id}")->assertInertia(fn (Assert $p) => $p
            ->where('programme.instruments.0.name', 'Needle driver')->where('programme.instruments.0.status', 'End of life')->where('programme.instruments.0.usable', false)
            ->where('programme.instruments.1.status', 'In use')->where('programme.instruments.1.left', 11)->where('programme.instruments.1.warn', false)->has('programme.cases', 2));
        $this->as($this->exec)->get('/toumai')->assertInertia(fn (Assert $p) => $p->component('Toumai/Index')->where('programmes.0.nearEnd', 1)->where('programmes.0.stepLabel', 'R5 Go-live'));
    }

    public function test_who_sees_and_works_on_a_programme(): void
    {
        $this->as($this->other)->get("/toumai/{$this->p->id}")->assertNotFound();
        $this->as($this->other)->get('/toumai')->assertInertia(fn (Assert $p) => $p->has('programmes', 0));
        $this->as($this->cae)->get('/toumai')->assertInertia(fn (Assert $p) => $p->has('programmes', 0));   // not assigned yet
        $this->p->update(['cae_id' => $this->cae->id]);
        $this->as($this->cae)->get('/toumai')->assertInertia(fn (Assert $p) => $p->has('programmes', 1));
        $this->as($this->rm)->get("/toumai/{$this->p->id}")->assertInertia(fn (Assert $p) => $p->where('canWork', true)->has('engineers', 1));
        $this->as(User::factory()->role(Role::Admin)->create())->put("/toumai/{$this->p->id}/site", [])->assertForbidden();
    }
}
