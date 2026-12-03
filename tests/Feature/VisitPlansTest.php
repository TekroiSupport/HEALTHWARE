<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Visits\VisitPlanRules;
use App\Domain\Visits\VisitRules;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Models\VisitPlan;
use App\Notifications\VisitPlanUpdate;
use App\Services\Visits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VisitPlansTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $rmWest;

    private User $execPune;

    private User $admin;

    private Account $sunrise;

    private Account $kims;

    private Account $ruby;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $vjw = Cluster::create(['region_id' => $south->id, 'name' => 'Vijayawada']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);

        $this->nsm = User::factory()->role(Role::Nsm)->create(['name' => 'Rajiv']);
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach([$hyd->id, $vjw->id]);
        $this->rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Vikram']);
        $this->rmWest->regions()->attach($west);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmWest->id, 'name' => 'Priya']);
        $this->execPune->clusters()->attach($pune);
        $this->admin = User::factory()->role(Role::Admin)->create();

        $acc = fn (string $name, Cluster $c) => Account::forceCreate(['company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => 'x', 'city' => $c->name, 'cluster_id' => $c->id]);
        $this->sunrise = $acc('Sunrise Multispeciality', $hyd);
        $this->kims = $acc('KIMS Vijayawada', $vjw);
        $this->ruby = $acc('Ruby Hall', $pune);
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

    private function add(User $u, string $date, Account $a, string $purpose = 'FOLLOW_UP', string $time = '10:00')
    {
        return $this->as($u)->post('/visit-plans/visits', ['date' => $date, 'time' => $time, 'account_id' => $a->id, 'purpose' => $purpose]);
    }

    private function gps(float $lat, float $lng, int $accuracy = 18): array
    {
        return ['method' => 'GPS', 'lat' => $lat, 'lng' => $lng, 'accuracy' => $accuracy];
    }

    public function test_the_week_plan_is_made_submitted_returned_and_approved_before_monday(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-11-26 10:00:00'); // Thursday before the week of 30 Nov

        $this->add($this->exec, '2026-12-01', $this->sunrise)->assertSessionHasNoErrors();
        $this->add($this->exec, '2026-12-04', $this->kims, 'DEMO', '15:30')->assertSessionHasNoErrors();
        $plan = VisitPlan::sole();
        $this->assertSame([VisitPlanRules::DRAFT, '2026-11-30'], [$plan->status, $plan->week_start->toDateString()]);
        $visit = Activity::where('account_id', $this->sunrise->id)->sole();
        $this->assertSame(['SITE_VISIT', 'Follow-up', 'FOLLOW_UP', $plan->id, '2026-12-01 10:00'], [$visit->type, $visit->subject, $visit->visit_purpose, $visit->visit_plan_id, $visit->starts_at->format('Y-m-d H:i')]);

        // only accounts the Exec sees, only Monday to Saturday, a known purpose
        $this->add($this->exec, '2026-12-02', $this->ruby)->assertNotFound();
        $this->add($this->exec, '2026-12-06', $this->sunrise)->assertSessionHasErrors('date');
        $this->add($this->exec, '2026-12-02', $this->sunrise, 'PARTY')->assertSessionHasErrors('purpose');
        // the NSM and Admin don't plan (Clinical Apps do: their own visit plans)
        $this->add($this->nsm, '2026-12-02', $this->sunrise)->assertForbidden();
        $this->add($this->admin, '2026-12-02', $this->sunrise)->assertForbidden();

        $this->as($this->exec)->get('/visit-plans?week=2026-12-02')->assertInertia(fn (Assert $p) => $p->component('VisitPlans/Index')
            ->where('week.start', '2026-11-30')->where('mine.plan.statusLabel', 'Draft')->where('mine.approver', 'Meera Nair')->where('mine.editable', true)
            ->has('mine.days', 6)->where('mine.days.1.visits.0.account', 'Sunrise Multispeciality')->where('mine.days.1.clusters.0', 'Hyderabad')
            ->where('mine.days.4.visits.0.purpose', 'Demo')->where('mine.days.4.visits.0.canRemove', true)->where('mine.days.4.visits.0.canCheckIn', false)
            ->where('team', null));
        $this->as($this->exec)->get('/visit-plans/accounts?q=kim')->assertJson([['name' => 'KIMS Vijayawada', 'sub' => 'Vijayawada · Vijayawada']]);
        $this->as($this->exec)->get('/visit-plans/accounts?q=ruby')->assertExactJson([]);

        // submit: the RM is told
        $this->as($this->exec)->post("/visit-plans/{$plan->id}/submit")->assertSessionHasNoErrors();
        $this->assertSame(VisitPlanRules::SUBMITTED, $plan->fresh()->status);
        Notification::assertSentTo($this->rm, VisitPlanUpdate::class, fn ($n) => $n->title === "Anand Rao's week plan to review" && $n->body === 'Week of 30 Nov · 2 visits');
        $this->add($this->exec, '2026-12-02', $this->sunrise)->assertSessionHasErrors('plan');
        $kims = Activity::where('account_id', $this->kims->id)->sole();
        $this->as($this->exec)->delete("/visit-plans/visits/{$kims->id}")->assertSessionHasErrors('plan');

        // the RM sees it to decide; another region's RM and Exec don't see it
        $this->as($this->rm)->get('/visit-plans?week=2026-11-30')->assertInertia(fn (Assert $p) => $p->where('team.0.owner', 'Anand Rao')
            ->where('team.0.toDecide', true)->where('team.0.visits', 2)->where('team.0.late', false)->where('mine.plan', null));
        $this->as($this->rmWest)->get('/visit-plans')->assertInertia(fn (Assert $p) => $p->has('team', 1)->where('team.0.owner', 'Priya')->where('team.0.statusLabel', 'No plan'));
        $this->as($this->rmWest)->get("/visit-plans/{$plan->id}")->assertNotFound();
        $this->as($this->rmWest)->post("/visit-plans/{$plan->id}/decide", ['approve' => true])->assertNotFound();
        $this->as($this->execPune)->post("/visit-plans/{$plan->id}/decide", ['approve' => true])->assertNotFound();
        $this->as($this->exec)->post("/visit-plans/{$plan->id}/decide", ['approve' => true])->assertSessionHasErrors('plan');
        $this->as($this->admin)->post("/visit-plans/{$plan->id}/decide", ['approve' => true])->assertForbidden();

        $this->as($this->rm)->get("/visit-plans/{$plan->id}")->assertInertia(fn (Assert $p) => $p->component('VisitPlans/Show')->where('canDecide', true)
            ->where('plan.owner', 'Anand Rao')->where('plan.weekLabel', 'Week of 30 Nov 2026')
            ->where('coverage', [['cluster' => 'Hyderabad', 'visits' => 1], ['cluster' => 'Vijayawada', 'visits' => 1]]));

        // returned needs a reason; the Exec is told and can change it
        $this->as($this->rm)->post("/visit-plans/{$plan->id}/decide", ['approve' => false, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->as($this->rm)->post("/visit-plans/{$plan->id}/decide", ['approve' => false, 'reason' => 'Add Secunderabad District Hospital'])->assertSessionHasNoErrors();
        $this->assertSame([VisitPlanRules::RETURNED, 'Add Secunderabad District Hospital'], [$plan->fresh()->status, $plan->fresh()->return_reason]);
        Notification::assertSentTo($this->exec, VisitPlanUpdate::class, fn ($n) => $n->title === 'Week plan returned');
        $this->as($this->exec)->delete("/visit-plans/visits/{$kims->id}")->assertSessionHasNoErrors();
        $this->assertNull(Activity::find($kims->id));
        $this->add($this->exec, '2026-12-03', $this->kims)->assertSessionHasNoErrors();

        // Sunday evening: still before Monday
        Carbon::setTestNow('2026-11-29 18:00:00');
        $this->as($this->exec)->post("/visit-plans/{$plan->id}/submit")->assertSessionHasNoErrors();
        $this->as($this->rm)->post("/visit-plans/{$plan->id}/decide", ['approve' => true])->assertSessionHasNoErrors();
        Notification::assertSentTo($this->exec, VisitPlanUpdate::class, fn ($n) => $n->title === 'Week plan approved');
        $this->as($this->exec)->get('/visit-plans?week=2026-11-30')->assertInertia(fn (Assert $p) => $p->where('mine.plan.statusLabel', 'Approved')
            ->where('mine.plan.decidedBy', 'Meera Nair')->where('mine.plan.decidedLate', false)->where('mine.plan.submittedLate', false)
            ->where('mine.editable', false)->where('mine.days.1.visits.0.canRemove', false));
        $this->add($this->exec, '2026-12-02', $this->sunrise)->assertSessionHasErrors('plan');

        // an RM's own plan goes to the NSM
        $this->add($this->rm, '2026-12-02', $this->kims)->assertSessionHasNoErrors();
        $rmPlan = VisitPlan::where('owner_id', $this->rm->id)->sole();
        $this->as($this->rm)->post("/visit-plans/{$rmPlan->id}/submit")->assertSessionHasNoErrors();
        Notification::assertSentTo($this->nsm, VisitPlanUpdate::class);
        $this->as($this->rm)->post("/visit-plans/{$rmPlan->id}/decide", ['approve' => true])->assertSessionHasErrors('plan');
        $this->as($this->nsm)->post("/visit-plans/{$rmPlan->id}/decide", ['approve' => true])->assertSessionHasNoErrors();
    }

    public function test_a_plan_approved_after_the_week_began_is_marked_late(): void
    {
        Carbon::setTestNow('2026-11-30 11:00:00'); // Monday
        $this->add($this->exec, '2026-12-01', $this->sunrise);
        $plan = VisitPlan::sole();
        $this->as($this->exec)->post("/visit-plans/{$plan->id}/submit");
        $this->as($this->rm)->get('/visit-plans')->assertInertia(fn (Assert $p) => $p->where('team.0.late', true));
        $this->as($this->rm)->post("/visit-plans/{$plan->id}/decide", ['approve' => true]);
        $this->as($this->exec)->get('/visit-plans')->assertInertia(fn (Assert $p) => $p->where('mine.plan.submittedLate', true)->where('mine.plan.decidedLate', true));

        // a week that is over cannot be submitted
        Carbon::setTestNow('2026-11-27 10:00:00');
        $this->add($this->execPune, '2026-11-28', $this->ruby);
        Carbon::setTestNow('2026-11-30 09:00:00');
        $old = VisitPlan::where('owner_id', $this->execPune->id)->sole();
        $this->as($this->execPune)->post("/visit-plans/{$old->id}/submit")->assertSessionHasErrors(['plan' => 'This week is over.']);
    }

    public function test_check_in_on_the_spot_and_unplanned_visits(): void
    {
        Carbon::setTestNow('2026-11-27 10:00:00');
        $v = app(Visits::class);
        $today = $v->addVisit($this->exec, ['date' => '2026-12-01', 'time' => '10:00', 'account_id' => $this->sunrise->id, 'purpose' => 'FOLLOW_UP', 'purpose_label' => 'Follow-up']);
        $tomorrow = $v->addVisit($this->exec, ['date' => '2026-12-02', 'time' => '10:00', 'account_id' => $this->kims->id, 'purpose' => 'DEMO', 'purpose_label' => 'Demo']);
        $plan = VisitPlan::sole();
        $v->submit($this->exec, $plan);
        $v->decide($this->rm, $plan, true, null);

        Carbon::setTestNow('2026-12-01 10:42:00');
        $url = fn (Activity $a) => "/activities/{$a->id}/check-in";

        $this->as($this->exec)->get("/activities/{$today->id}")->assertInertia(fn (Assert $p) => $p->where('canCheckIn', true)->where('maxAccuracy', 250));
        $this->as($this->rm)->get("/activities/{$today->id}")->assertInertia(fn (Assert $p) => $p->where('canCheckIn', false));
        $this->as($this->exec)->get("/activities/{$tomorrow->id}")->assertInertia(fn (Assert $p) => $p->where('canCheckIn', false));

        $this->as($this->exec)->post($url($tomorrow), $this->gps(17.43, 78.45))->assertSessionHasErrors('visit');
        $this->as($this->exec)->post($url($today), $this->gps(17.43, 78.45, 600))->assertSessionHasErrors('location');
        $this->as($this->exec)->post($url($today), ['method' => 'NO_FIX', 'note' => ''])->assertSessionHasErrors('note');
        $this->as($this->exec)->post($url($today), ['lat' => 17.43])->assertSessionHasErrors('method');
        $this->as($this->rm)->post($url($today), $this->gps(17.43, 78.45))->assertNotFound();      // only the owner checks in
        $this->as($this->admin)->post($url($today), $this->gps(17.43, 78.45))->assertForbidden();

        $this->as($this->exec)->post($url($today), $this->gps(17.4239, 78.4483, 18))->assertSessionHasNoErrors()->assertSessionHas('status', 'Checked in at 10:42.');
        $a = $today->fresh();
        $this->assertSame(['2026-12-01 10:42', 'GPS', 17.4239, 78.4483, 18], [$a->checked_in_at->format('Y-m-d H:i'), $a->check_in_method, (float) $a->check_in_lat, (float) $a->check_in_lng, $a->check_in_accuracy_m]);
        $this->as($this->exec)->post($url($today), $this->gps(17.43, 78.45))->assertSessionHasErrors(['visit' => 'Already checked in.']);
        $this->as($this->exec)->get("/activities/{$today->id}")->assertInertia(fn (Assert $p) => $p->where('canCheckIn', false)
            ->where('activity.checkedIn', '01 Dec 2026, 10:42 · location to 18 m')->where('activity.inPlan', true)->where('canWork', true));
        $this->as($this->exec)->get('/visit-plans')->assertInertia(fn (Assert $p) => $p->where('mine.days.1.visits.0.state', 'Checked in 10:42')
            ->where('mine.days.1.visits.0.checkIn', 'GPS · 18 m'));

        // the outcome is logged as for any activity
        $this->as($this->exec)->post("/activities/{$today->id}/complete", ['outcome' => 'INTERESTED', 'next_action' => 'NONE'])->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', $today->fresh()->status);

        // an unplanned visit: reason, then checked in at once
        $this->as($this->exec)->post('/visits/unplanned', ['account_id' => $this->kims->id, 'method' => 'GPS', 'lat' => 16.5, 'lng' => 80.6, 'accuracy' => 30])->assertSessionHasErrors('reason');
        $this->as($this->exec)->post('/visits/unplanned', ['account_id' => $this->ruby->id, 'reason' => 'NEARBY', 'method' => 'NO_FIX', 'note' => 'x'])->assertNotFound();
        $this->as($this->exec)->post('/visits/unplanned', ['account_id' => $this->kims->id, 'reason' => 'NEARBY', 'method' => 'NO_FIX', 'note' => ''])->assertSessionHasErrors('note');
        $this->assertSame(2, Activity::count(), 'nothing is kept when the check-in is refused');
        $res = $this->as($this->exec)->post('/visits/unplanned', ['account_id' => $this->kims->id, 'reason' => 'NEARBY', 'method' => 'NO_FIX', 'note' => 'Basement OT, no signal']);
        $u = Activity::whereNull('visit_plan_id')->sole();
        $res->assertRedirect("/activities/{$u->id}");
        $this->assertSame(['SITE_VISIT', 'Unplanned visit · Nearby', 'NEARBY', 'NO_FIX', null, 'Basement OT, no signal', 'PLANNED'],
            [$u->type, $u->subject, $u->unplanned_reason, $u->check_in_method, $u->check_in_lat, $u->check_in_note, $u->status]);
        $this->as($this->exec)->get('/visit-plans')->assertInertia(fn (Assert $p) => $p->where('mine.unplanned.0.account', 'KIMS Vijayawada')
            ->where('mine.summary.visited', 1)->where('mine.summary.unplanned', 1)->where('mine.summary.open', 1)->where('mine.summary.missed', 0));
        $this->as($this->rm)->post('/visits/unplanned', ['account_id' => $this->kims->id, 'reason' => 'NEARBY', 'method' => 'NO_FIX', 'note' => 'x'])->assertRedirect();
        $this->as($this->nsm)->post('/visits/unplanned', ['account_id' => $this->kims->id, 'reason' => 'NEARBY', 'method' => 'NO_FIX', 'note' => 'x'])->assertForbidden();
    }

    public function test_travel_and_plan_vs_actual_in_r23_and_on_the_dashboard(): void
    {
        Carbon::setTestNow('2026-11-27 10:00:00');
        $v = app(Visits::class);
        $plan = fn (User $u, string $date, Account $a) => $v->addVisit($u, ['date' => $date, 'time' => '10:00', 'account_id' => $a->id, 'purpose' => 'FOLLOW_UP', 'purpose_label' => 'Follow-up']);
        $first = $plan($this->exec, '2026-12-01', $this->sunrise);
        $second = $plan($this->exec, '2026-12-01', $this->kims);
        $missed = $plan($this->exec, '2026-12-01', $this->sunrise);
        $plan($this->exec, '2026-12-05', $this->sunrise); // still to come
        $pune = $plan($this->execPune, '2026-12-01', $this->ruby);

        Carbon::setTestNow('2026-12-01 10:00:00');
        $v->checkIn($this->exec, $first, $this->gps(17.3616, 78.4747));
        Carbon::setTestNow('2026-12-01 12:00:00');
        $v->checkIn($this->exec, $second, $this->gps(17.4337, 78.5016));
        Carbon::setTestNow('2026-12-01 15:00:00');
        $v->unplanned($this->exec, ['account_id' => $this->sunrise->id, 'reason' => 'CUSTOMER_CALLED', 'method' => 'NO_FIX', 'note' => 'No signal']);
        Carbon::setTestNow('2026-12-01 17:00:00');
        $v->unplanned($this->exec, ['account_id' => $this->sunrise->id, 'reason' => 'NEARBY', ...$this->gps(17.3616, 78.4747)]);
        $v->checkIn($this->execPune, $pune, $this->gps(18.53, 73.87));

        Carbon::setTestNow('2026-12-03 09:00:00');
        $leg = round(2 * VisitRules::distanceKm(17.3616, 78.4747, 17.4337, 78.5016), 1);
        $km = fn (float $want) => fn ($got) => abs((float) $got - $want) < 0.001; // JSON drops the .0 of whole numbers
        $this->as($this->exec)->get('/reports/R23?period=2026-12')->assertInertia(fn (Assert $p) => $p->component('Reports/Show')
            ->has('rows', 2)->where('rows.0.date', '2026-12-01')->where('rows.0.owner', 'Anand Rao')
            ->where('rows.0.planned', 3)->where('rows.0.visited', 2)->where('rows.0.missed', 1)->where('rows.0.unplanned', 2)
            ->where('rows.0.checkIns', 4)->where('rows.0.withLocation', 3)->where('rows.0.km', $km($leg))->where('rows.0.amount', null)
            ->where('rows.1.date', '2026-12-05')->where('rows.1.planned', 1)->where('rows.1.km', 0)
            ->where('totals.km', $km($leg))->where('notes', ['No rate per km is set, so only the distance is shown [D12].', '1 check-in had no location and adds no distance.'])
            ->where('columns', fn ($c) => ! in_array('amount', array_column(collect($c)->all(), 'key'), true)));

        // with a rate, the amount; national roles see everyone
        config(['crm.travel_rate_per_km' => 5.0]);
        $this->as($this->nsm)->get('/reports/R23?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 3)
            ->where('totals.amount', $km(round($leg * 5, 2)))->where('rows.1.owner', 'Priya')->where('rows.1.km', 0));
        $this->as($this->nsm)->get('/reports/R23?period=2026-12&owner='.$this->execPune->id)->assertInertia(fn (Assert $p) => $p->has('rows', 1));
        $this->as($this->rmWest)->get('/reports/R23?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.owner', 'Priya'));
        $codes = array_column($this->as($this->exec)->get('/reports')->viewData('page')['props']['reports'], 'href', 'code');
        $this->assertSame('/reports/R23', $codes['R23']);

        $this->as($this->rm)->get('/?period=2026-12')->assertInertia(fn (Assert $p) => $p->where('crm.visits.planned', 4)->where('crm.visits.visited', 2)
            ->where('crm.visits.missed', 1)->where('crm.visits.unplanned', 2)->where('crm.visits.km', $km($leg))->where('crm.visits.compliance', 66.7));
    }
}
