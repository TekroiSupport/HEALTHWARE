<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Demo;
use App\Models\DemoUnit;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Notifications\DemoUpdate;
use App\Notifications\Escalation;
use App\Services\Opportunities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemosTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execPune;

    private User $approver;

    private User $cae;

    private User $wh;

    private User $reg;

    private User $admin;

    private Opportunity $opp;

    private DemoUnit $us1001;

    private DemoUnit $rw2001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-04 10:00:00'); // a Monday
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->artisan('crm:import-items', ['file' => base_path('database/sample/items.csv'), '--apply' => true]);

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->artisan('crm:import-demo-units', ['file' => base_path('database/sample/demo-units.csv'), '--apply' => true])->assertSuccessful();
        $this->us1001 = DemoUnit::where('serial', 'US-1001')->sole();
        $this->rw2001 = DemoUnit::where('serial', 'RW-2001')->sole();

        $this->nsm = User::factory()->role(Role::Nsm)->create(['name' => 'Rajiv Menon']);
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id]);
        $this->execPune->clusters()->attach($pune);
        $this->approver = User::factory()->role(Role::DemoApprover)->create(['name' => 'Suresh Demo']);
        $this->cae = User::factory()->role(Role::ClinicalApps)->create(['name' => 'Priyanka S.']);
        $this->wh = User::factory()->role(Role::Warehouse)->create();
        $this->reg = User::factory()->role(Role::Regulatory)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();

        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id]);
        $this->opp = app(Opportunities::class)->create($this->exec, [
            'title' => 'bk5000 for urology', 'account_id' => $account->id, 'contact_name' => 'Dr. Kavitha Reddy',
            'principal_id' => Principal::where('code', 'BK')->value('id'), 'channel' => 'direct',
            'expected_value' => 2800000, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE',
        ], [['product' => 'BK_ULTRASOUND', 'description' => 'bk5000', 'quantity' => 1, 'unit_value' => 2800000]]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function request(User $who, array $overrides = []): TestResponse
    {
        return $this->as($who)->post("/opportunities/{$this->opp->id}/demos", array_merge([
            'unit_id' => $this->us1001->id, 'starts_on' => '2027-01-11', 'ends_on' => '2027-01-14',
            'site' => 'Sunrise, urology OT', 'reason' => 'Wants to compare image quality',
            'lines' => [['item_code' => 'BK-5000', 'quantity' => 1], ['item_code' => 'BK-X12C4', 'quantity' => 1]],
        ], $overrides));
    }

    private function requested(): Demo
    {
        $this->request($this->exec)->assertSessionHasNoErrors();

        return Demo::latest('id')->first();
    }

    public function test_the_unit_import_checks_every_row_first(): void
    {
        $this->assertSame(4, DemoUnit::count());
        $this->assertTrue($this->us1001->is_ultrasound);            // from the item
        $this->assertFalse($this->rw2001->is_ultrasound);
        $this->assertSame('DEMO-HYD', $this->us1001->warehouse_code);

        $bad = tempnam(sys_get_temp_dir(), 'du');
        file_put_contents($bad, "serial,item_code,model,principal,ultrasound,region,warehouse,location,condition,active,cost_per_demo\n"
            ."US-9,NOPE,x,BK,,South,W,Here,GOOD,yes,\nUS-10,,y,BK,,Mars,W,Here,BROKEN,yes,\nUS-11,,z,BK,yes,,W,Here,,,\n");
        $this->artisan('crm:import-demo-units', ['file' => $bad, '--apply' => true])
            ->expectsOutputToContain('Line 2: unknown item "NOPE".')
            ->expectsOutputToContain('Line 3: unknown region "Mars".')
            ->assertFailed();
        $this->assertSame(4, DemoUnit::count());
        unlink($bad);
    }

    public function test_an_exec_requests_a_demo_and_the_approver_is_told(): void
    {
        Notification::fake();
        $this->as($this->exec)->get("/opportunities/{$this->opp->id}/demos/new")->assertInertia(fn (Assert $p) => $p->component('Demos/Create')
            ->where('units.0.serial', 'US-1001')                    // the opportunity's principal first
            ->where('units.0.earliest', '2027-01-07')
            ->where('items.0.code', fn ($c) => str_starts_with($c, 'BK-')));

        $this->request($this->exec)->assertSessionHasNoErrors();

        $d = Demo::sole();
        $this->assertSame('REQUESTED', $d->status);
        $this->assertSame('DM-'.(1000 + $d->id), $d->demo_no);
        $this->assertSame(['bk5000 ultrasound system', 'X12C4 curved transducer'], $d->lines()->orderBy('id')->pluck('description')->all());
        Notification::assertSentTo($this->approver, DemoUpdate::class);
        Notification::assertNotSentTo($this->cae, DemoUpdate::class);
    }

    public function test_booking_rules_are_enforced_by_the_server(): void
    {
        $this->request($this->exec, ['starts_on' => '2027-01-06'])
            ->assertSessionHasErrors(['starts_on' => 'An ultrasound demo can start 3 days from today at the earliest (7 Jan 2027).']);
        $this->request($this->exec, ['reason' => '', 'site' => ''])->assertSessionHasErrors(['reason' => 'Say why the customer needs the demo.', 'site' => 'Say where the demo will be.']);
        $this->request($this->exec, ['lines' => [['item_code' => 'NOPE', 'quantity' => 1]]])->assertSessionHasErrors('lines.0.item_code');

        $this->requested();
        // the same unit, overlapping the 7-day buffer: refused, saying who has it and when it is free
        $this->request($this->exec, ['starts_on' => '2027-01-20', 'ends_on' => '2027-01-22'])
            ->assertSessionHasErrors(['starts_on' => 'US-1001 is held by Anand Rao (DM-1001) at Sunrise until 21 Jan 2027. Next free for these many days: 22 Jan 2027.']);
        $this->request($this->exec, ['starts_on' => '2027-01-22', 'ends_on' => '2027-01-24'])->assertSessionHasNoErrors();

        // a unit that needs service cannot be booked
        $this->rw2001->update(['condition' => 'NEEDS_SERVICE']);
        $this->request($this->exec, ['unit_id' => $this->rw2001->id, 'lines' => []])->assertSessionHasErrors('unit_id');
        $this->assertSame(2, Demo::count());
    }

    public function test_who_may_request(): void
    {
        $this->request($this->execPune)->assertNotFound();
        $this->request($this->admin)->assertForbidden();
        $this->request($this->approver)->assertForbidden();     // sees it (national), does not work on it
        $this->request($this->rm)->assertSessionHasNoErrors();  // the Exec's RM may
    }

    public function test_approval_allocates_the_engineer_and_tells_everyone(): void
    {
        $d = $this->requested();
        Notification::fake();

        $this->as($this->exec)->post("/demos/{$d->id}/approve", ['cae_id' => $this->cae->id])->assertForbidden();
        $this->as($this->approver)->post("/demos/{$d->id}/approve", [])->assertSessionHasErrors(['cae_id' => 'Choose a Clinical Apps Engineer.']);
        $this->as($this->approver)->post("/demos/{$d->id}/approve", ['cae_id' => $this->exec->id])->assertSessionHasErrors('cae_id');

        $this->as($this->approver)->post("/demos/{$d->id}/approve", [
            'cae_id' => $this->cae->id, 'change_lines' => true, 'lines' => [['item_code' => 'BK-BGK', 'quantity' => 2]], 'remarks' => 'Add the biopsy kit',
        ])->assertSessionHasNoErrors();

        $d->refresh();
        $this->assertSame('PCPNDT_PENDING', $d->status);            // ultrasound
        $this->assertSame($this->cae->id, $d->cae_id);
        $this->assertSame(['BK-BGK'], $d->lines()->pluck('item_code')->all());
        foreach ([$this->exec, $this->cae, $this->wh, $this->reg] as $u) {
            Notification::assertSentTo($u, DemoUpdate::class);
        }
        $this->as($this->approver)->post("/demos/{$d->id}/approve", ['cae_id' => $this->cae->id])->assertSessionHasErrors('status');

        // the engineer now sees it; stage B may be entered
        $this->as($this->cae)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->where('demo.engineer', 'Priyanka S.')->where('demo.statusLabel', 'PCPNDT pending'));
        $this->as($this->exec)->post("/opportunities/{$this->opp->id}/move", ['stage' => 'B'])->assertSessionHasNoErrors();
        $this->assertSame('B', $this->opp->refresh()->stage->value);
    }

    public function test_a_non_ultrasound_demo_is_approved_straight_away(): void
    {
        $this->request($this->exec, ['unit_id' => $this->rw2001->id, 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-05', 'lines' => []])->assertSessionHasNoErrors();
        $d = Demo::sole();
        $this->as($this->approver)->post("/demos/{$d->id}/approve", ['cae_id' => $this->cae->id])->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $d->refresh()->status);
    }

    public function test_reject_and_cancel_need_a_reason_and_free_the_dates(): void
    {
        $d = $this->requested();
        $this->as($this->approver)->post("/demos/{$d->id}/reject", [])->assertSessionHasErrors(['reason' => 'Say why it is not approved.']);
        $this->as($this->approver)->post("/demos/{$d->id}/reject", ['reason' => 'Unit due for calibration'])->assertSessionHasNoErrors();
        $this->assertSame('REJECTED', $d->refresh()->status);

        $again = $this->requested();                                 // the dates are free again
        $this->as($this->execPune)->post("/demos/{$again->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->as($this->wh)->post("/demos/{$again->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->as($this->exec)->post("/demos/{$again->id}/cancel", ['reason' => 'Doctor travelling'])->assertSessionHasNoErrors();
        $this->assertSame('CANCELLED', $again->refresh()->status);
        $this->as($this->exec)->post("/demos/{$again->id}/cancel", ['reason' => 'again'])->assertSessionHasErrors('status');
        $this->requested();
    }

    public function test_an_extension_waits_for_the_approver_and_moves_the_block(): void
    {
        $d = $this->requested();
        $this->as($this->exec)->post("/demos/{$d->id}/extend", ['ends_on' => '2027-01-16', 'reason' => 'x'])
            ->assertSessionHasErrors(['ends_on' => 'Only a booked demo that has not come back can be extended.']);
        $this->as($this->approver)->post("/demos/{$d->id}/approve", ['cae_id' => $this->cae->id]);
        // another booking from 25 Jan
        $this->request($this->exec, ['starts_on' => '2027-01-25', 'ends_on' => '2027-01-26'])->assertSessionHasNoErrors();

        $this->as($this->exec)->post("/demos/{$d->id}/extend", ['ends_on' => '2027-01-14', 'reason' => 'x'])
            ->assertSessionHasErrors(['ends_on' => 'The new end date must be after the current end date.']);
        $this->as($this->exec)->post("/demos/{$d->id}/extend", ['ends_on' => '2027-01-18', 'reason' => 'More cases'])->assertSessionHasErrors('ends_on'); // into the next booking's start
        $this->as($this->approver)->post("/demos/{$d->id}/extend", ['ends_on' => '2027-01-17', 'reason' => 'x'])->assertForbidden();

        Notification::fake();
        $this->as($this->exec)->post("/demos/{$d->id}/extend", ['ends_on' => '2027-01-17', 'reason' => 'More cases'])->assertSessionHasNoErrors();
        Notification::assertSentTo($this->approver, DemoUpdate::class);
        $this->assertSame('2027-01-14', $d->refresh()->ends_on->toDateString()); // not before approval
        $this->as($this->exec)->post("/demos/{$d->id}/extend", ['ends_on' => '2027-01-17', 'reason' => 'x'])
            ->assertSessionHasErrors(['ends_on' => 'An extension is already waiting for approval.']);

        $this->as($this->approver)->post("/demos/{$d->id}/extension", ['action' => 'reject'])->assertSessionHasErrors(['remarks' => 'Say why the extension is not approved.']);
        $this->as($this->approver)->post("/demos/{$d->id}/extension", ['action' => 'approve'])->assertSessionHasNoErrors();
        $d->refresh();
        $this->assertSame('2027-01-17', $d->ends_on->toDateString());
        $this->assertSame('2027-01-14', $d->booked_ends_on->toDateString());
        $this->assertNull($d->extension_to);
        Notification::assertSentTo($this->exec, DemoUpdate::class, fn ($n) => str_contains($n->title, 'extended to 17 Jan'));

        // the unit is now blocked to 24 Jan
        $this->request($this->exec, ['starts_on' => '2027-01-24', 'ends_on' => '2027-01-24'])->assertSessionHasErrors('starts_on');
    }

    public function test_who_sees_demos_and_the_screens(): void
    {
        $d = $this->requested();

        $this->as($this->execPune)->get("/demos/{$d->id}")->assertNotFound();
        $this->as($this->cae)->get("/demos/{$d->id}")->assertNotFound();            // not allocated yet
        $this->as($this->wh)->get("/demos/{$d->id}")->assertOk();
        $this->as($this->rm)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->where('can.cancel', true)->where('can.approve', false));
        $this->as($this->approver)->get("/demos/{$d->id}")->assertInertia(fn (Assert $p) => $p->component('Demos/Show')
            ->where('can.approve', true)->where('can.cancel', true)->where('engineers.0.name', 'Priyanka S.')->has('demo.lines', 2));

        $this->as($this->approver)->get('/demos?filter=waiting')->assertInertia(fn (Assert $p) => $p->component('Demos/Index')
            ->where('kpis.waiting', 1)->where('isApprover', true)->has('bookings.data', 1)->where('bookings.data.0.waiting', true));
        $this->as($this->execPune)->get('/demos')->assertInertia(fn (Assert $p) => $p->where('kpis.waiting', 0)->has('bookings.data', 0));

        $this->as($this->exec)->get('/demos?tab=units')->assertInertia(fn (Assert $p) => $p
            ->where('units', fn ($units) => collect($units)->firstWhere('serial', 'US-1001')['stateLabel'] === 'Available'
                && collect($units)->firstWhere('serial', 'US-1001')['bookedFrom'] === '11 Jan'));

        $this->travelTo('2027-01-12 09:00:00');
        $this->as($this->exec)->get('/demos?tab=units')->assertInertia(fn (Assert $p) => $p->has('units', 4)
            ->where('units', fn ($units) => collect($units)->firstWhere('serial', 'US-1001')['stateLabel'] === 'Booked'
                && collect($units)->firstWhere('serial', 'US-1001')['holder'] === 'Anand Rao'
                && collect($units)->firstWhere('serial', 'US-1001')['nextFree'] === '22 Jan 2027'));

        $this->as($this->exec)->get("/opportunities/{$this->opp->id}")->assertInertia(fn (Assert $p) => $p->has('demos', 1)->where('canRequestDemo', true));
        $this->as($this->cae)->get('/clinical/demos')->assertOk();
    }

    public function test_a_request_waiting_a_day_escalates_to_the_nsm_once(): void
    {
        $d = $this->requested();
        Notification::fake();
        $this->artisan('crm:send-escalations')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travel(25)->hours();
        $this->artisan('crm:send-escalations')->assertSuccessful();
        $this->artisan('crm:send-escalations')->assertSuccessful();
        Notification::assertSentToTimes($this->nsm, Escalation::class, 1);

        $this->as($this->approver)->post("/demos/{$d->id}/approve", ['cae_id' => $this->cae->id]);
        $this->assertNull($d->refresh()->escalated_at);
        $this->assertNull($d->waiting_since);
    }
}
