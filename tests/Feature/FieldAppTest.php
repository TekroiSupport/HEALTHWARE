<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\FieldChange;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Models\VisitPlan;
use App\Services\Activities;
use App\Services\Opportunities;
use App\Services\Visits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FieldAppTest extends TestCase
{
    use RefreshDatabase;

    private User $rm;

    private User $exec;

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

        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach([$hyd->id, $vjw->id]);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $nsm->id, 'name' => 'Priya']);
        $this->execPune->clusters()->attach($pune);
        $this->admin = User::factory()->role(Role::Admin)->create();

        $acc = fn (string $name, Cluster $c) => Account::forceCreate(['company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => 'Road 1', 'city' => $c->name, 'cluster_id' => $c->id]);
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

    private function visit(User $u, string $date, Account $a, string $time = '10:00'): Activity
    {
        return app(Visits::class)->addVisit($u, ['date' => $date, 'time' => $time, 'account_id' => $a->id, 'purpose' => 'FOLLOW_UP', 'purpose_label' => 'Follow-up']);
    }

    private function push(User $u, string $kind, array $payload, ?string $id = null, bool $keepMine = false)
    {
        return $this->as($u)->postJson('/today/sync', ['client_id' => $id ?? (string) Str::uuid(), 'kind' => $kind, 'payload' => $payload, 'keep_mine' => $keepMine]);
    }

    private function gps(array $o = []): array
    {
        return ['method' => 'GPS', 'lat' => 17.4239, 'lng' => 78.4483, 'accuracy' => 18, ...$o];
    }

    public function test_today_keeps_the_plan_and_account_360_on_the_phone(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');
        $today = $this->visit($this->exec, '2026-12-03', $this->sunrise);
        $this->visit($this->exec, '2026-12-04', $this->kims, '15:30');
        $this->visit($this->exec, '2026-12-05', $this->kims); // the day after tomorrow: not kept
        $this->visit($this->execPune, '2026-12-03', $this->ruby);
        app(Activities::class)->plan($this->exec, ['type' => 'CALL', 'subject' => 'Call Dr. Rao', 'starts_at' => '2026-12-01 11:00:00', 'account_id' => $this->kims->id]); // overdue by Thursday
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha Reddy', 'specialty' => 'UROLOGY', 'mobile' => '+919848012345']);
        $doctor->accounts()->attach($this->sunrise, ['is_primary' => true]);
        app(Opportunities::class)->create($this->exec, [
            'title' => 'Logic 4K tower', 'account_id' => $this->sunrise->id, 'contact_name' => 'Dr. Kavitha Reddy',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'direct',
            'expected_value' => 1800000, 'expected_close_on' => '2027-01-31', 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Tower', 'quantity' => 1, 'unit_value' => 1800000]]);
        $done = app(Activities::class)->plan($this->rm, ['type' => 'MEETING', 'subject' => 'Met the MS', 'starts_at' => '2026-11-30 10:00:00', 'account_id' => $this->sunrise->id]);
        app(Activities::class)->complete($this->rm, $done, ['outcome' => 'INTERESTED', 'next_action' => 'NONE']);

        Carbon::setTestNow('2026-12-03 08:00:00');
        $this->as($this->exec)->get('/today')->assertInertia(fn (Assert $p) => $p->component('Field/Today')
            ->where('pack.userId', $this->exec->id)->where('pack.today', '2026-12-03')
            ->has('pack.activities', 2)->where('pack.activities.0.id', $today->id)->where('pack.activities.0.isVisit', true)->where('pack.activities.0.inPlan', true)
            ->where('pack.activities.1.date', '2026-12-04')
            ->has('pack.overdue', 1)->where('pack.overdue.0.subject', 'Call Dr. Rao')
            ->where("pack.accounts360.{$this->sunrise->id}.doctors.0.mobile", '+91 98480 12345')
            ->where("pack.accounts360.{$this->sunrise->id}.opportunities.0.title", 'Logic 4K tower')
            ->where("pack.accounts360.{$this->sunrise->id}.recent.0.by", 'Meera Nair')
            ->has("pack.accounts360.{$this->kims->id}")
            ->where('pack.myAccounts', fn ($a) => collect($a)->pluck('name')->all() === ['KIMS Vijayawada', 'Sunrise Multispeciality'])
            ->where('pack.options.maxAccuracy', 250)
            ->where('tabs', fn ($t) => collect($t)->pluck('href', 'label')->all() === ['Today' => '/today', 'Accounts' => '/accounts', 'Pipeline' => '/opportunities', 'Demos' => '/demos'])
            ->where('auth.user.id', $this->exec->id));

        $this->as($this->exec)->get('/today/pack')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('userId', $this->exec->id)->assertJsonCount(2, 'activities');
        // only the user's own plan; another region's accounts never
        $this->as($this->execPune)->get('/today/pack')->assertJsonCount(1, 'activities')->assertJsonPath('accounts360.'.$this->ruby->id.'.name', 'Ruby Hall')
            ->assertJsonMissingPath('accounts360.'.$this->sunrise->id);
        $this->as($this->rm)->get('/today/pack')->assertJsonCount(0, 'activities');
        $this->as($this->exec)->get('/today/sync')->assertInertia(fn (Assert $p) => $p->component('Field/Sync'));
    }

    public function test_changes_made_offline_are_applied_once_with_the_time_they_were_made(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');
        $v = $this->visit($this->exec, '2026-12-03', $this->sunrise);

        Carbon::setTestNow('2026-12-03 18:00:00'); // back online in the evening
        $id = (string) Str::uuid();
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T10:42:00+05:30', ...$this->gps()], $id)
            ->assertOk()->assertJson(['status' => 'applied', 'message' => 'Checked in at 10:42.', 'activityId' => $v->id]);
        $this->assertSame(['2026-12-03 10:42', 'GPS', 18], [$v->fresh()->checked_in_at->format('Y-m-d H:i'), $v->fresh()->check_in_method, $v->fresh()->check_in_accuracy_m]);
        // sent twice (the reply was lost): nothing changes
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T10:50:00+05:30', ...$this->gps()], $id)->assertJson(['status' => 'applied', 'message' => 'Checked in at 10:42.']);
        $this->assertSame('10:42', $v->fresh()->checked_in_at->format('H:i'));
        $this->assertSame(1, FieldChange::count());
        // a UTC time from the phone is read in India time
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T05:20:00Z', ...$this->gps()])->assertJson(['status' => 'conflict', 'message' => 'This visit was already checked in at 10:42. The first check-in is kept.', 'canKeepMine' => false]);

        $this->push($this->exec, 'complete', ['activity_id' => $v->id, 'at' => '2026-12-03T11:30:00+05:30', 'outcome' => 'INTERESTED', 'next_action' => 'QUOTE', 'follow_up_on' => '2026-12-05', 'remarks' => 'Wants two transducers'])
            ->assertJson(['status' => 'applied', 'message' => 'Done. Follow-up planned for Sat 5 Dec.']);
        $this->assertSame(['COMPLETED', 'INTERESTED', 'Wants two transducers'], [$v->fresh()->status, $v->fresh()->outcome, $v->fresh()->remarks]);

        // an unplanned visit made offline, then its outcome
        $u = $this->push($this->exec, 'unplanned', ['account_id' => $this->kims->id, 'reason' => 'NEARBY', 'at' => '2026-12-03T15:05:00+05:30', 'method' => 'NO_FIX', 'note' => 'Basement'])
            ->assertJson(['status' => 'applied', 'message' => 'Unplanned visit saved, checked in at 15:05.'])->json('activityId');
        $made = Activity::find($u);
        $this->assertSame(['2026-12-03 15:05', '2026-12-03 15:05', 'NEARBY', 'Unplanned visit · Nearby'], [$made->starts_at->format('Y-m-d H:i'), $made->checked_in_at->format('Y-m-d H:i'), $made->unplanned_reason, $made->subject]);
        $this->push($this->exec, 'complete', ['activity_id' => $u, 'at' => '2026-12-03T15:40:00+05:30', 'outcome' => 'NO_RESPONSE', 'next_action' => 'NONE'])->assertJson(['status' => 'applied', 'message' => 'Done.']);

        // a follow-up chosen offline counts from the day it was chosen
        Carbon::setTestNow('2026-12-06 09:00:00');
        $w = app(Activities::class)->plan($this->exec, ['type' => 'CALL', 'subject' => 'Call', 'starts_at' => '2026-12-04 10:00:00', 'account_id' => $this->kims->id]);
        $this->push($this->exec, 'complete', ['activity_id' => $w->id, 'at' => '2026-12-04T10:30:00+05:30', 'outcome' => 'CALL_BACK', 'next_action' => 'CALL', 'follow_up_on' => '2026-12-05'])->assertJson(['status' => 'applied']);
    }

    public function test_what_cannot_be_applied_says_why(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');
        $v = $this->visit($this->exec, '2026-12-03', $this->sunrise);
        $tomorrow = $this->visit($this->exec, '2026-12-04', $this->sunrise);
        $other = $this->visit($this->execPune, '2026-12-03', $this->ruby);
        Carbon::setTestNow('2026-12-03 12:00:00');
        $at = '2026-12-03T11:00:00+05:30';

        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T12:30:00+05:30', ...$this->gps()])->assertJson(['status' => 'failed'])
            ->assertJsonPath('message', 'The phone\'s clock is ahead of the real time. Correct the phone\'s date and time, then sync again.');
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-11-25T11:00:00+05:30', ...$this->gps()])->assertJson(['status' => 'failed']);
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, ...$this->gps()])->assertJsonPath('message', 'The time it was saved on the phone is missing.');
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => $at, ...$this->gps(['accuracy' => 900])])->assertJson(['status' => 'failed'])->assertJsonPath('errors.location', fn ($m) => str_contains($m, '900 m'));
        $this->push($this->exec, 'check_in', ['activity_id' => $tomorrow->id, 'at' => $at, ...$this->gps()])->assertJson(['status' => 'failed'])->assertJsonPath('errors.visit', fn ($m) => str_contains($m, 'day of the visit'));
        $this->push($this->exec, 'check_in', ['activity_id' => $other->id, 'at' => $at, ...$this->gps()])->assertJson(['status' => 'failed', 'message' => 'This visit is not yours, or no longer exists.']);
        $this->push($this->exec, 'complete', ['activity_id' => $v->id, 'at' => $at, 'outcome' => 'PARTY', 'next_action' => 'NONE'])->assertJson(['status' => 'failed'])->assertJsonStructure(['errors' => ['outcome']]);
        $this->push($this->exec, 'complete', ['activity_id' => $v->id, 'at' => $at, 'outcome' => 'INTERESTED', 'next_action' => 'CALL'])->assertJsonPath('errors.follow_up_on', 'Set the follow-up date.');
        $this->push($this->exec, 'unplanned', ['account_id' => $this->ruby->id, 'reason' => 'NEARBY', 'at' => $at, ...$this->gps()])->assertJson(['status' => 'failed', 'message' => 'This account is not one of yours.']);
        $this->assertSame(['PLANNED', null], [$v->fresh()->status, $v->fresh()->checked_in_at]);
        $this->assertSame(0, Activity::whereNull('visit_plan_id')->count(), 'no visit was made for the refused unplanned one');

        // a failed change can be sent again once put right: it is not stuck as failed
        $id = (string) Str::uuid();
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T12:30:00+05:30', ...$this->gps()], $id)->assertJson(['status' => 'failed']);
        Carbon::setTestNow('2026-12-03 12:40:00');
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T12:30:00+05:30', ...$this->gps()], $id)->assertJson(['status' => 'applied']);

        // the request itself
        $this->push($this->exec, 'delete_everything', [])->assertStatus(422);
        $this->as($this->exec)->postJson('/today/sync', ['client_id' => 'not-a-uuid', 'kind' => 'check_in', 'payload' => ['x' => 1]])->assertStatus(422);
        $this->push($this->admin, 'check_in', ['activity_id' => $v->id, 'at' => $at, ...$this->gps()])->assertForbidden();
    }

    public function test_conflicts_are_shown_and_the_user_decides(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');
        $v = $this->visit($this->exec, '2026-12-03', $this->sunrise);
        $w = $this->visit($this->exec, '2026-12-03', $this->kims, '14:00');

        // while the Exec is offline, the RM cancels one visit and reschedules the other
        Carbon::setTestNow('2026-12-03 09:00:00');
        app(Activities::class)->cancel($this->rm, $v, 'Hospital closed for audit');
        $moved = app(Activities::class)->reschedule($this->rm, $w, '2026-12-08 10:00', 'Dr. away');

        Carbon::setTestNow('2026-12-03 18:00:00');
        $this->push($this->exec, 'check_in', ['activity_id' => $v->id, 'at' => '2026-12-03T10:00:00+05:30', ...$this->gps()])
            ->assertJson(['status' => 'conflict', 'message' => 'This visit was cancelled while you were offline, so it was not checked in.', 'canKeepMine' => false]);

        $id = (string) Str::uuid();
        $out = ['activity_id' => $w->id, 'at' => '2026-12-03T14:30:00+05:30', 'outcome' => 'INTERESTED', 'next_action' => 'NONE', 'remarks' => 'Met the HOD anyway'];
        $this->push($this->exec, 'complete', $out, $id)->assertJson(['status' => 'conflict', 'canKeepMine' => true])
            ->assertJsonPath('message', 'This activity was rescheduled while you were offline. Keep yours as a separate activity, or discard it.');
        $this->assertSame('RESCHEDULED', $w->fresh()->status, 'never overwritten');
        // asked again without a choice: still a conflict, nothing done
        $this->push($this->exec, 'complete', $out, $id)->assertJson(['status' => 'conflict']);
        $this->assertSame(3, Activity::count()); // the two visits and the rescheduled one

        // the Exec keeps theirs: a separate activity, done when it was done; the RM's change stands
        $kept = $this->push($this->exec, 'complete', $out, $id, keepMine: true)->assertJson(['status' => 'applied', 'message' => 'Done.'])->json('activityId');
        $k = Activity::find($kept);
        $this->assertNotSame($w->id, $k->id);
        $this->assertSame(['COMPLETED', 'SITE_VISIT', $this->kims->id, '2026-12-03 14:30', 'INTERESTED'], [$k->status, $k->type, $k->account_id, $k->starts_at->format('Y-m-d H:i'), $k->outcome]);
        $this->assertStringContainsString('Logged on the phone offline', $k->remarks);
        $this->assertSame(['RESCHEDULED', 'PLANNED'], [$w->fresh()->status, $moved->fresh()->status]);
        // and once applied, it stays applied
        $this->push($this->exec, 'complete', $out, $id, keepMine: true)->assertJson(['status' => 'applied', 'activityId' => $kept]);
        $this->assertSame(4, Activity::count());
    }

    public function test_week_plans_are_decided_on_the_phone(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->visit($this->exec, '2026-12-01', $this->sunrise);
        $this->visit($this->exec, '2026-12-02', $this->kims, '15:00');
        $plan = VisitPlan::sole();
        app(Visits::class)->submit($this->exec, $plan);
        $at = '2026-11-26T11:00:00+05:30';
        Carbon::setTestNow('2026-11-26 12:00:00');

        // the RM's Today holds the plan in full, to decide without signal
        $this->as($this->rm)->get('/today/pack')->assertJsonPath('waiting.plans.0.owner', 'Anand Rao')->assertJsonPath('waiting.plans.0.visits', 2)
            ->assertJsonPath('waiting.plans.0.week', 'Week of 30 Nov')->assertJsonPath('waiting.plans.0.late', false)
            ->assertJsonPath('waiting.plans.0.days.1.visits.0.account', 'KIMS Vijayawada')->assertJsonPath('waiting.plans.0.days.1.clusters.0', 'Vijayawada');
        $this->as($this->exec)->get('/today/pack')->assertJsonCount(0, 'waiting.plans');
        $this->as($this->execPune)->get('/today/pack')->assertJsonCount(0, 'waiting.plans');

        $this->push($this->rm, 'plan_decision', ['plan_id' => $plan->id, 'approve' => false, 'at' => $at])->assertJson(['status' => 'failed'])->assertJsonPath('errors.reason', 'Say what to change.');
        $this->push($this->exec, 'plan_decision', ['plan_id' => $plan->id, 'approve' => true, 'at' => $at])->assertJson(['status' => 'failed'])
            ->assertJsonPath('errors.plan', 'Only the manager of the person who planned can decide.');
        $this->push($this->execPune, 'plan_decision', ['plan_id' => $plan->id, 'approve' => true, 'at' => $at])->assertJson(['status' => 'failed', 'message' => 'This week plan is not one you can see.']);

        $this->push($this->rm, 'plan_decision', ['plan_id' => $plan->id, 'approve' => true, 'at' => $at])->assertJson(['status' => 'applied', 'message' => 'Week plan approved.']);
        $this->assertSame(['APPROVED', $this->rm->id], [$plan->fresh()->status, $plan->fresh()->decided_by]);
        // decided again from another phone: the plan changed meanwhile, nothing applied
        $this->push($this->rm, 'plan_decision', ['plan_id' => $plan->id, 'approve' => false, 'reason' => 'Add Guntur', 'at' => $at])
            ->assertJson(['status' => 'conflict', 'message' => 'This week plan changed while you were offline: it is now approved. Your decision was not applied.']);
        $this->assertSame('APPROVED', $plan->fresh()->status);
        $this->as($this->rm)->get('/today/pack')->assertJsonCount(0, 'waiting.plans');
    }

    public function test_the_app_installs_and_signing_out_clears_the_phone(): void
    {
        // signed out: the phone is told so (it keeps its changes and asks to sign in)
        $this->postJson('/today/sync', [])->assertUnauthorized();

        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['Healthware CRM', 'standalone', '/'], [$manifest['name'], $manifest['display'], $manifest['start_url']]);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
            [$w, $h] = getimagesize(public_path(ltrim($icon['src'], '/')));
            $this->assertSame($icon['sizes'], "{$w}x{$h}");
        }
        $this->assertFileExists(public_path('sw.js'));
        $this->assertFileExists(public_path('offline.html'));
        $this->as($this->exec)->get('/today')->assertSee('rel="manifest"', false);

        $this->as($this->exec)->post('/logout')->assertRedirect('/login')->assertHeader('Clear-Site-Data', '"cache", "storage"');
    }
}
