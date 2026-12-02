<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Notifications\ActivityReminder;
use App\Notifications\Escalation;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ActivitiesTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execPune;

    private User $admin;

    private Account $sunrise;

    private Account $ruby;

    private Cluster $hyd;

    private bool $inactiveExpected = false;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $this->hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($this->hyd);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id]);
        $this->execPune->clusters()->attach($pune);
        $this->admin = User::factory()->role(Role::Admin)->create();

        $this->sunrise = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
        $this->ruby = Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruby Hall', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Pune', 'cluster_id' => $pune->id]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function opportunity(): Opportunity
    {
        return app(Opportunities::class)->create($this->exec, [
            'title' => 'Logic 4K tower', 'account_id' => $this->sunrise->id, 'contact_name' => 'Dr. X',
            'principal_id' => Principal::where('code', 'RW')->value('id'), 'channel' => 'direct',
            'expected_value' => 200000, 'expected_close_on' => now()->addMonth()->toDateString(), 'source' => 'WEBSITE',
        ], [['product' => 'RW_LOGIC_4K', 'description' => 'Tower', 'quantity' => 1, 'unit_value' => 200000]]);
    }

    private function plan(User $who, array $overrides = []): TestResponse
    {
        return $this->as($who)->post('/activities', array_merge([
            'type' => 'CALL', 'subject' => 'Call about the tower', 'starts_at' => now()->addDay()->format('Y-m-d').'T10:00',
            'account_id' => $this->sunrise->id,
        ], $overrides));
    }

    public function test_plan_from_an_opportunity_fills_its_account(): void
    {
        $opp = $this->opportunity();
        $this->plan($this->exec, ['account_id' => null, 'opportunity_id' => $opp->id])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Activity planned.');

        $a = Activity::sole();
        $this->assertSame('PLANNED', $a->status);
        $this->assertSame($this->exec->id, $a->owner_id);
        $this->assertSame($this->sunrise->id, $a->account_id);
        $this->assertSame(now()->addDay()->format('Y-m-d').' 10:00', $a->starts_at->format('Y-m-d H:i'));
    }

    public function test_plan_needs_a_link_a_known_type_and_a_visible_record(): void
    {
        $this->plan($this->exec, ['account_id' => null])->assertSessionHasErrors('links');
        $this->plan($this->exec, ['type' => 'PARTY'])->assertSessionHasErrors('type');
        $this->plan($this->exec, ['subject' => ''])->assertSessionHasErrors('subject');
        $this->plan($this->exec, ['account_id' => $this->ruby->id])->assertNotFound();
        $this->assertSame(0, Activity::count());
    }

    public function test_admin_cannot_plan_or_work_activities(): void
    {
        $this->plan($this->admin)->assertForbidden();
        $this->plan($this->exec);
        $a = Activity::sole();
        $this->as($this->admin)->post("/activities/{$a->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->as($this->admin)->post("/activities/{$a->id}/complete", [])->assertForbidden();
    }

    public function test_complete_with_a_next_action_plans_the_follow_up(): void
    {
        $this->plan($this->exec);
        $a = Activity::sole();
        $done = fn (array $data) => $this->as($this->exec)->post("/activities/{$a->id}/complete", $data);

        $done([])->assertSessionHasErrors(['outcome', 'next_action']);
        $done(['outcome' => 'OTHER', 'next_action' => 'NONE'])->assertSessionHasErrors('remarks');
        $done(['outcome' => 'INTERESTED', 'next_action' => 'VISIT'])->assertSessionHasErrors('follow_up_on');
        $done(['outcome' => 'INTERESTED', 'next_action' => 'VISIT', 'follow_up_on' => now()->toDateString()])->assertSessionHasErrors('follow_up_on');

        $on = now()->addDays(5)->toDateString();
        $done(['outcome' => 'DEMO_REQUESTED', 'next_action' => 'VISIT', 'follow_up_on' => $on, 'remarks' => 'Wants to see it'])
            ->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertSame('COMPLETED', $a->status);
        $this->assertNotNull($a->completed_at);
        $next = Activity::findOrFail($a->follow_up_activity_id);
        $this->assertSame('SITE_VISIT', $next->type);
        $this->assertSame('PLANNED', $next->status);
        $this->assertSame("{$on} 10:00", $next->starts_at->format('Y-m-d H:i'));
        $this->assertSame($this->sunrise->id, $next->account_id);

        // done is done
        $done(['outcome' => 'INTERESTED', 'next_action' => 'NONE'])->assertSessionHasErrors('status');
    }

    public function test_complete_with_no_next_action_plans_nothing(): void
    {
        $this->plan($this->exec);
        $a = Activity::sole();
        $this->as($this->exec)->post("/activities/{$a->id}/complete", ['outcome' => 'NOT_INTERESTED', 'next_action' => 'NONE'])->assertSessionHasNoErrors();
        $this->assertSame(1, Activity::count());
        $this->assertNull($a->refresh()->follow_up_activity_id);
    }

    public function test_reschedule_and_cancel(): void
    {
        $this->plan($this->exec);
        $a = Activity::sole();

        $this->as($this->exec)->post("/activities/{$a->id}/reschedule", ['starts_at' => now()->subHour()->format('Y-m-d\TH:i')])->assertSessionHasErrors('starts_at');
        $when = now()->addDays(3)->format('Y-m-d').'T15:30';
        $response = $this->as($this->exec)->post("/activities/{$a->id}/reschedule", ['starts_at' => $when, 'reason' => 'Doctor in OT']);

        $a->refresh();
        $this->assertSame('RESCHEDULED', $a->status);
        $new = Activity::findOrFail($a->rescheduled_to_id);
        $response->assertRedirect("/activities/{$new->id}");
        $this->assertSame('PLANNED', $new->status);
        $this->assertStringContainsString('Doctor in OT', $a->remarks);

        $this->as($this->exec)->post("/activities/{$new->id}/cancel", [])->assertSessionHasErrors(['reason' => 'Say why it is cancelled.']);
        $this->as($this->exec)->post("/activities/{$new->id}/cancel", ['reason' => 'Order lost'])->assertSessionHasNoErrors();
        $this->assertSame('CANCELLED', $new->refresh()->status);
    }

    public function test_who_sees_and_works_an_activity(): void
    {
        $this->plan($this->exec);
        $a = Activity::sole();

        $this->as($this->execPune)->get("/activities/{$a->id}")->assertNotFound();
        $this->as($this->execPune)->post("/activities/{$a->id}/cancel", ['reason' => 'x'])->assertNotFound();

        // the owner's RM may work it; the owner sees it
        $this->as($this->rm)->get("/activities/{$a->id}")->assertInertia(fn (Assert $p) => $p->component('Activities/Show')->where('canWork', true)
            ->where('activity.links.account.name', 'Sunrise'));
        $this->as($this->exec)->get("/activities/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('canWork', true));
    }

    public function test_the_week_view_and_home(): void
    {
        $this->travelTo('2026-12-02 11:00:00'); // a Wednesday morning, so "in an hour" is still today
        $this->plan($this->exec, ['starts_at' => now()->addHour()->format('Y-m-d\TH:i'), 'subject' => 'Today call']);
        Activity::create(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Missed call', 'starts_at' => now()->subDays(2), 'status' => 'PLANNED',
            'owner_id' => $this->exec->id, 'account_id' => $this->sunrise->id, 'created_by' => $this->exec->id]);

        $this->as($this->exec)->get('/activities')->assertInertia(fn (Assert $p) => $p->component('Activities/Index')
            ->where('who', 'mine')->where('canSeeTeam', false)
            ->has('days', 7)->has('overdue', 1)->where('overdue.0.subject', 'Missed call')->where('overdue.0.overdue', true));

        // the RM sees the team's
        $this->as($this->rm)->get('/activities?who=team')->assertInertia(fn (Assert $p) => $p->where('who', 'team')->where('canSeeTeam', true)
            ->where('planned', fn ($n) => $n >= 1));
        $this->as($this->execPune)->get('/activities?who=team')->assertInertia(fn (Assert $p) => $p->where('planned', 0));

        $this->as($this->exec)->get('/')->assertInertia(fn (Assert $p) => $p->component('Home')
            ->has('today', 1)->where('today.0.subject', 'Today call')->has('overdue', 1));
    }

    public function test_panels_on_lead_opportunity_account_and_doctor_pages(): void
    {
        $opp = $this->opportunity();
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Ramesh Kumar', 'specialty' => 'UROLOGY', 'mobile' => '+919848012345']);
        $doctor->accounts()->attach($this->sunrise->id, ['is_primary' => true]);

        $this->plan($this->exec, ['opportunity_id' => $opp->id, 'doctor_id' => $doctor->id]);

        $this->as($this->exec)->get("/opportunities/{$opp->id}")->assertInertia(fn (Assert $p) => $p->has('activities.items', 1)
            ->where('activities.link', ['opportunity_id' => $opp->id])->where('activities.canPlan', true));
        $this->as($this->exec)->get("/accounts/{$this->sunrise->id}")->assertInertia(fn (Assert $p) => $p->has('activities.items', 1));
        $this->as($this->exec)->get("/doctors/{$doctor->id}")->assertInertia(fn (Assert $p) => $p->has('activities.items', 1));
        $this->as($this->admin)->get("/accounts/{$this->sunrise->id}")->assertInertia(fn (Assert $p) => $p->where('activities.canPlan', false));
    }

    public function test_marking_a_lead_contacted_logs_the_contact_and_the_follow_up(): void
    {
        $lead = Lead::create(['company' => 'HWPL', 'contact_name' => 'Dr. X', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY',
            'hospital_name' => 'H', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id, 'product_interest' => 'BK_ULTRASOUND',
            'source' => 'WEBSITE', 'status' => 'ASSIGNED', 'owner_id' => $this->exec->id]);
        $on = now()->addDays(3)->toDateString();

        $this->as($this->exec)->post("/leads/{$lead->id}/move", ['status' => 'CONTACTED', 'communication_type' => 'VISIT', 'follow_up_on' => $on])
            ->assertSessionHasNoErrors();

        $logged = Activity::where('lead_id', $lead->id)->orderBy('id')->get();
        $this->assertCount(2, $logged);
        $this->assertSame(['SITE_VISIT', 'COMPLETED'], [$logged[0]->type, $logged[0]->status]);
        $this->assertSame(['FOLLOW_UP', 'PLANNED', "{$on} 10:00"], [$logged[1]->type, $logged[1]->status, $logged[1]->starts_at->format('Y-m-d H:i')]);

        $this->as($this->exec)->get("/leads/{$lead->id}")->assertInertia(fn (Assert $p) => $p->has('activities.items', 2));
    }

    public function test_doctor_last_contact_and_inactive_opportunities(): void
    {
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Ramesh Kumar', 'specialty' => 'UROLOGY', 'mobile' => '+919848012345']);
        $doctor->accounts()->attach($this->sunrise->id, ['is_primary' => true]);
        Activity::create(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Called', 'starts_at' => '2026-11-20 11:00:00', 'status' => 'COMPLETED', 'completed_at' => now(),
            'owner_id' => $this->exec->id, 'doctor_id' => $doctor->id, 'created_by' => $this->exec->id]);

        $this->as($this->exec)->get('/doctors')->assertInertia(fn (Assert $p) => $p->where('doctors.data.0.lastContact', fn ($v) => str_contains((string) $v, '20 Nov')));

        $opp = $this->opportunity();
        $flag = fn () => $this->as($this->exec)->get('/opportunities')->assertInertia(fn (Assert $p) => $p->where('columns.0.cards.0.inactive', $this->inactiveExpected));
        Opportunity::whereKey($opp->id)->update(['created_at' => now()->subDays(40)]);
        $this->inactiveExpected = true;
        $flag();
        Activity::create(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Called', 'starts_at' => now()->subDays(2), 'status' => 'COMPLETED', 'completed_at' => now(),
            'owner_id' => $this->exec->id, 'opportunity_id' => $opp->id, 'account_id' => $this->sunrise->id, 'created_by' => $this->exec->id]);
        $this->inactiveExpected = false;
        $flag();
    }

    public function test_reminders_go_once_and_pop_up(): void
    {
        Notification::fake();
        $soon = Activity::create(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Soon', 'starts_at' => now()->addMinutes(20), 'status' => 'PLANNED',
            'owner_id' => $this->exec->id, 'account_id' => $this->sunrise->id, 'created_by' => $this->exec->id]);
        Activity::create(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Later', 'starts_at' => now()->addHours(3), 'status' => 'PLANNED',
            'owner_id' => $this->exec->id, 'account_id' => $this->sunrise->id, 'created_by' => $this->exec->id]);

        $this->artisan('crm:send-reminders')->expectsOutput('Reminded 1.')->assertSuccessful();
        $this->artisan('crm:send-reminders')->expectsOutput('Reminded 0.')->assertSuccessful();

        Notification::assertSentToTimes($this->exec, ActivityReminder::class, 1);
        Notification::assertSentTo($this->exec, ActivityReminder::class, fn ($n) => $n->toArray($this->exec)['popup'] === true
            && $n->toArray($this->exec)['url'] === "/activities/{$soon->id}");
    }

    public function test_the_layout_pops_up_unread_reminders(): void
    {
        $soon = Activity::create(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Soon', 'starts_at' => now()->addMinutes(20), 'status' => 'PLANNED',
            'owner_id' => $this->exec->id, 'account_id' => $this->sunrise->id, 'created_by' => $this->exec->id]);
        $this->exec->notify(new ActivityReminder($soon));
        $this->exec->notify(new Escalation('Not a pop-up', 'x', '/'));

        $this->as($this->exec)->get('/activities')->assertInertia(fn (Assert $p) => $p->has('popups', 1)
            ->where('popups.0.title', fn ($t) => str_contains($t, 'Soon')));
    }

    public function test_an_unworked_lead_escalates_to_the_rm_once(): void
    {
        Notification::fake();
        $lead = Lead::create(['company' => 'HWPL', 'contact_name' => 'Dr. Slow', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY',
            'hospital_name' => 'H', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id, 'product_interest' => 'BK_ULTRASOUND',
            'source' => 'WEBSITE', 'status' => 'ASSIGNED', 'owner_id' => $this->exec->id, 'assigned_at' => now()->subHours(25)]);
        Lead::create(['company' => 'HWPL', 'contact_name' => 'Dr. Fresh', 'mobile' => '+919000000002', 'specialty' => 'UROLOGY',
            'hospital_name' => 'H', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id, 'product_interest' => 'BK_ULTRASOUND',
            'source' => 'WEBSITE', 'status' => 'ASSIGNED', 'owner_id' => $this->exec->id, 'assigned_at' => now()->subHours(2)]);

        $this->artisan('crm:send-escalations')->assertSuccessful();
        $this->artisan('crm:send-escalations')->assertSuccessful();

        Notification::assertSentToTimes($this->rm, Escalation::class, 1);
        Notification::assertSentTo($this->rm, Escalation::class, fn ($n) => $n->toArray($this->rm)['url'] === "/leads/{$lead->id}");
        Notification::assertNotSentTo($this->exec, Escalation::class);
        $this->assertNotNull($lead->refresh()->escalated_at);
    }
}
