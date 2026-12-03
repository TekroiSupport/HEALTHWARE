<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\CaeSkill;
use App\Models\CaeTraining;
use App\Models\Cluster;
use App\Models\Installation;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Sap\SapInstalledBase;
use App\Services\Activities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class ClinicalDeskTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $cae;

    private User $caePune;

    private User $exec;

    private Account $sunrise;

    private Account $gandhi;

    private Account $ruby;

    /** @var list<list<string>> */
    public array $asked = [];

    public bool $sapDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rm->regions()->attach($south);
        $this->cae = User::factory()->role(Role::ClinicalApps)->create(['manager_id' => $this->rm->id, 'name' => 'Priyanka S.']);
        $this->cae->clusters()->attach($hyd);
        $this->caePune = User::factory()->role(Role::ClinicalApps)->create(['manager_id' => $this->nsm->id]);
        $this->caePune->clusters()->attach($pune);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id]);
        $this->exec->clusters()->attach($hyd);
        $acc = fn (string $n, Cluster $c, ?string $code) => Account::forceCreate(['company' => 'HWPL', 'name' => $n, 'classification' => 'CORPORATE', 'address' => 'x', 'city' => $c->name, 'cluster_id' => $c->id, 'sap_card_code' => $code]);
        $this->sunrise = $acc('Sunrise', $hyd, 'C30001');
        $this->gandhi = $acc('Gandhi Hospital', $hyd, 'C30002');
        $acc('Lotus Nursing Home', $hyd, null);
        $this->ruby = $acc('Ruby Hall', $pune, 'C40001');

        // SAP's equipment cards, as HWPL's OINS answers for capital equipment
        $test = $this;
        $this->app->instance(SapInstalledBase::class, new class($test) extends SapInstalledBase
        {
            public function __construct(private ClinicalDeskTest $t) {}

            public function equipment(array $cards, string $since, int $limit = 1000): array
            {
                if ($this->t->sapDown) {
                    throw new RuntimeException('SQL Server is unreachable');
                }
                $this->t->asked[] = $cards;
                $all = [
                    ['sapCard' => 501, 'customer' => 'C30001', 'item' => 'BK-5000', 'name' => 'bk5000 ultrasound', 'serial' => 'BK5-0091', 'delivered' => '2026-10-01', 'group' => 'Ultrasound - Equipt'],
                    ['sapCard' => 502, 'customer' => 'C30002', 'item' => 'DO-D3P', 'name' => 'Dornier Delta III Pro', 'serial' => 'D3-114', 'delivered' => '2026-06-01', 'group' => 'Lithotripter - Delta'],
                    ['sapCard' => 503, 'customer' => 'C40001', 'item' => 'RW-4K', 'name' => 'Logic 4K tower', 'serial' => 'RW-77', 'delivered' => '2026-09-01', 'group' => 'RW-Equipment'],
                ];

                return array_values(array_filter($all, fn ($c) => in_array($c['customer'], $cards, true)));
            }
        });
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

    private function postInstallVisit(Account $a, string $at): void
    {
        $v = app(Activities::class)->plan($this->cae, ['type' => 'SITE_VISIT', 'subject' => 'Post-installation visit', 'starts_at' => $at, 'account_id' => $a->id]);
        $v->update(['visit_purpose' => 'POST_INSTALL']);
        app(Activities::class)->complete($this->cae, $v, ['outcome' => 'INTERESTED', 'next_action' => 'NONE'], substr($at, 0, 10));
    }

    public function test_the_desk_reads_the_installed_base_from_sap_for_the_engineers_clusters(): void
    {
        // the CRM's installation report dates the bk5000 more precisely than SAP's delivery
        Installation::forceCreate(['sap_card' => 501, 'serial' => 'BK5-0091', 'item_code' => 'BK-5000', 'installed_on' => '2026-10-15', 'location' => 'OT 3',
            'report_file' => 'x.pdf', 'report_file_name' => 'x.pdf', 'created_by' => $this->cae->id]);
        $this->postInstallVisit($this->gandhi, '2026-07-02 11:00:00');

        $this->as($this->cae)->get('/clinical?tab=post')->assertInertia(fn (Assert $p) => $p->component('Clinical/Desk')->where('self', true)->where('sapError', null)
            ->has('post', 2)
            // the most overdue first
            ->where('post.0.site', 'Gandhi Hospital')->where('post.0.dateFrom', 'delivered')->where('post.0.done', 1)->where('post.0.next', '30 Aug 2026')
            ->where('post.1.site', 'Sunrise')->where('post.1.dateFrom', 'installed')->where('post.1.date', '15 Oct 2026')->where('post.1.overdue', true)->where('post.1.daysLate', 19)
            ->where('post.1.next', '14 Nov 2026')
            ->where('kpis.2.value', '2 overdue'));
        $this->assertSame([['C30001', 'C30002']], array_map(fn ($c) => collect($c)->sort()->values()->all(), $this->asked), 'only the customers of the engineer\'s clusters');

        // SAP down: said so, the rest of the desk still works
        $this->sapDown = true;
        $this->as($this->cae)->get('/clinical')->assertOk()->assertInertia(fn (Assert $p) => $p->where('sapError', 'SAP could not be read just now, so the installed base is not shown.')->has('post', 0));
    }

    public function test_utilisation_is_logged_per_unit_and_flagged_under_sixty_percent(): void
    {
        $this->as($this->cae)->post('/clinical/equipment/501/usage', ['expected' => 20, 'month' => '2026-11', 'cases' => 10])->assertSessionHasNoErrors();
        $this->as($this->cae)->post('/clinical/equipment/502/usage', ['expected' => 30])->assertSessionHasNoErrors();
        $this->as($this->cae)->post('/clinical/equipment/501/usage', ['month' => '2027-01', 'cases' => 5])->assertSessionHasErrors('month');
        $this->as($this->cae)->post('/clinical/equipment/503/usage', ['expected' => 10])->assertNotFound(); // another cluster's unit
        $this->as($this->caePune)->post('/clinical/equipment/501/usage', ['expected' => 10])->assertNotFound();
        $this->as($this->rm)->post('/clinical/equipment/501/usage', ['expected' => 10])->assertForbidden();

        $this->as($this->cae)->get('/clinical?tab=util')->assertInertia(fn (Assert $p) => $p
            ->where('util.0.site', 'Sunrise')->where('util.0.percent', 50)->where('util.0.low', true)->where('util.0.lastMonth', 10)
            ->where('util.1.expected', 30)->where('util.1.percent', null)->where('kpis.3.value', 1)->where('options.lastMonth', '2026-11'));
    }

    public function test_skills_and_training(): void
    {
        $bk = Principal::where('code', 'BK')->value('id');
        $this->as($this->cae)->post('/clinical/skills', ['principal_id' => $bk, 'level' => 'EXPERT'])->assertSessionHasNoErrors();
        $this->as($this->cae)->post('/clinical/skills', ['principal_id' => $bk, 'level' => 'CERTIFIED', 'note' => 'console'])->assertSessionHasNoErrors();
        $this->assertSame(['CERTIFIED', 'console'], [CaeSkill::sole()->level, CaeSkill::sole()->note]);
        $this->as($this->cae)->post('/clinical/skills', ['principal_id' => $bk, 'level' => 'GURU'])->assertSessionHasErrors('level');
        $this->as($this->exec)->post('/clinical/skills', ['principal_id' => $bk, 'level' => 'EXPERT'])->assertForbidden();

        $base = ['account_id' => $this->sunrise->id, 'principal_id' => $bk, 'topic' => 'bk5000 IOUS user training'];
        $this->as($this->cae)->post('/clinical/trainings', [...$base, 'trained_on' => '2026-12-10', 'status' => 'SCHEDULED'])->assertSessionHasNoErrors();
        $this->as($this->cae)->post('/clinical/trainings', [...$base, 'trained_on' => '2026-12-10', 'status' => 'COMPLETED', 'trainees' => 6])->assertSessionHasErrors('trained_on');
        $this->as($this->cae)->post('/clinical/trainings', [...$base, 'account_id' => $this->ruby->id, 'trained_on' => '2026-12-10', 'status' => 'SCHEDULED'])->assertNotFound();
        $this->as($this->cae)->post('/clinical/trainings', [...$base, 'trained_on' => '2025-11-20', 'status' => 'COMPLETED', 'trainees' => 8, 'certificates' => true])->assertSessionHasNoErrors();
        $t = CaeTraining::where('status', 'SCHEDULED')->sole();
        $this->as($this->cae)->put("/clinical/trainings/{$t->id}", ['status' => 'COMPLETED', 'trained_on' => '2026-12-03'])->assertSessionHasErrors('trainees');
        $this->as($this->caePune)->put("/clinical/trainings/{$t->id}", ['status' => 'COMPLETED', 'trained_on' => '2026-12-03', 'trainees' => 4])->assertNotFound();

        $this->as($this->cae)->get('/clinical?tab=skills')->assertInertia(fn (Assert $p) => $p->where('skills.0.levelLabel', 'Certified')
            ->where('trainings.0.statusLabel', 'Scheduled')->where('trainings.1.statusLabel', 'Refresher due')->where('kpis.1.value', 2)->where('kpis.1.sub', '1 refresher or follow-up due'));
        $this->as($this->cae)->put("/clinical/trainings/{$t->id}", ['status' => 'COMPLETED', 'trained_on' => '2026-12-03', 'trainees' => 5, 'certificates' => true])->assertSessionHasNoErrors();
        $this->assertSame(['COMPLETED', 5], [$t->fresh()->status, $t->fresh()->trainees]);
    }

    public function test_who_sees_whose_desk_and_clinical_visit_plans(): void
    {
        $this->as($this->rm)->get("/clinical?engineer={$this->cae->id}")->assertInertia(fn (Assert $p) => $p->where('self', false)->where('engineer.name', 'Priyanka S.'));
        $this->as($this->nsm)->get("/clinical?engineer={$this->caePune->id}")->assertOk();
        $this->as($this->caePune)->get("/clinical?engineer={$this->cae->id}")->assertNotFound();
        $this->as($this->exec)->get('/clinical')->assertForbidden();
        $this->as($this->rm)->get("/clinical?engineer={$this->exec->id}")->assertNotFound();

        // the calendar: clinical visits from three days ago to ten ahead
        $v = app(Activities::class)->plan($this->cae, ['type' => 'SITE_VISIT', 'subject' => 'x', 'starts_at' => '2026-12-05 10:00:00', 'account_id' => $this->gandhi->id]);
        $v->update(['visit_purpose' => 'APPLICATION_SUPPORT']);
        app(Activities::class)->plan($this->cae, ['type' => 'SITE_VISIT', 'subject' => 'later', 'starts_at' => '2026-12-20 10:00:00', 'account_id' => $this->gandhi->id]);
        $this->as($this->cae)->get('/clinical')->assertInertia(fn (Assert $p) => $p->has('calendar', 1)->where('calendar.0.what', 'Application support')->where('calendar.0.state', 'planned'));

        // their own visit plans, with clinical purposes, approved by their RM
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->as($this->cae)->post('/visit-plans/visits', ['date' => '2026-12-01', 'time' => '10:00', 'account_id' => $this->sunrise->id, 'purpose' => 'PROSPECTING'])->assertSessionHasErrors('purpose');
        $this->as($this->cae)->post('/visit-plans/visits', ['date' => '2026-12-01', 'time' => '10:00', 'account_id' => $this->sunrise->id, 'purpose' => 'POST_INSTALL'])->assertSessionHasNoErrors();
        $this->assertSame(['Post-installation visit', 'POST_INSTALL'], [Activity::latest('id')->first()->subject, Activity::latest('id')->first()->visit_purpose]);
        $this->as($this->cae)->get('/clinical/visit-plans?week=2026-11-30')->assertInertia(fn (Assert $p) => $p->component('VisitPlans/Index')->where('base', '/clinical/visit-plans')
            ->where('options.purposes.0.code', 'DEMO_SUPPORT')->where('mine.approver', $this->rm->name)->where('menuKey', 'clinical-visit-plans'));
        $this->as($this->rm)->get('/visit-plans?week=2026-11-30')->assertInertia(fn (Assert $p) => $p->where('team', fn ($t) => collect($t)->contains('owner', 'Priyanka S.')));
        $this->as($this->cae)->get('/clinical')->assertInertia(fn (Assert $p) => $p->where('nav', fn ($n) => collect($n)->firstWhere('key', 'clinical-desk')['href'] === '/clinical'
            && collect($n)->firstWhere('key', 'clinical-visit-plans')['href'] === '/clinical/visit-plans'));
    }
}
