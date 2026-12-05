<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use App\Services\Visits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SiteQrTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $otherExec;

    private Account $sunrise;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:20:00');
        Lookup::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->exec = User::factory()->role(Role::Exec)->create(['name' => 'Anand']);
        $this->exec->clusters()->attach($hyd);
        $this->otherExec = User::factory()->role(Role::Exec)->create();
        $this->otherExec->clusters()->attach($pune);
        $this->sunrise = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id, 'owner_id' => $this->exec->id]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function token(): string
    {
        $this->as($this->exec)->get("/accounts/{$this->sunrise->id}/site-qr")->assertOk();

        return (string) $this->sunrise->refresh()->site_token;
    }

    public function test_the_sheet_and_a_new_code(): void
    {
        $this->as($this->exec)->get("/accounts/{$this->sunrise->id}")->assertInertia(fn (Assert $p) => $p->where('canSiteQr', true));
        $this->as($this->exec)->get("/accounts/{$this->sunrise->id}/site-qr")->assertInertia(fn (Assert $p) => $p->component('Accounts/SiteQr')
            ->where('url', fn ($u) => preg_match('#/c/[A-Za-z0-9]{32}$#', $u) === 1)->where('account.name', 'Sunrise'));
        $old = $this->sunrise->refresh()->site_token;
        // opened again, the code and its date come from the database
        $this->as($this->exec)->get("/accounts/{$this->sunrise->id}/site-qr")->assertOk()->assertInertia(fn (Assert $p) => $p->where('issuedAt', '15 Dec 2026'));
        $this->assertSame($old, $this->sunrise->refresh()->site_token);   // the same code until a new one is asked for
        $this->as($this->exec)->post("/accounts/{$this->sunrise->id}/site-qr")->assertSessionHas('status');
        $this->assertNotSame($old, $this->sunrise->refresh()->site_token);
        $this->assertSame('reissued', AuditLog::where('kind', 'Site QR')->sole()->action);
        $this->as($this->exec)->get("/c/{$old}")->assertInertia(fn (Assert $p) => $p->component('Field/SiteCheckIn')->where('account', null));

        // another Exec, not the owner, outside the territory: no sheet
        $this->as($this->otherExec)->get("/accounts/{$this->sunrise->id}/site-qr")->assertNotFound();
    }

    public function test_scanning_checks_in_todays_visit(): void
    {
        $visit = app(Visits::class)->addVisit($this->exec, ['date' => '2026-12-15', 'time' => '10:00', 'account_id' => $this->sunrise->id, 'purpose' => 'FOLLOW_UP', 'purpose_label' => 'Follow-up']);
        $token = $this->token();
        $this->as($this->exec)->get("/c/{$token}")->assertInertia(fn (Assert $p) => $p->where('account.name', 'Sunrise')
            ->where('visits.0.id', $visit->id)->where('visits.0.open', true)->where('mayLog', true));

        $this->as($this->exec)->post("/c/{$token}", ['activity_id' => $visit->id, 'lat' => 17.4123, 'lng' => 78.4567, 'accuracy' => 15])
            ->assertRedirect("/activities/{$visit->id}")->assertSessionHas('status', 'Checked in at Sunrise by its site QR, 10:20.');
        $visit->refresh();
        $this->assertSame(['QR', 17.4123, 15], [$visit->check_in_method, (float) $visit->check_in_lat, $visit->check_in_accuracy_m]);
        $this->as($this->exec)->get("/activities/{$visit->id}")->assertInertia(fn (Assert $p) => $p->where('activity.checkedIn', fn ($v) => str_ends_with($v, 'site QR · location to 15 m')));
        // twice: refused
        $this->as($this->exec)->post("/c/{$token}", ['activity_id' => $visit->id])->assertSessionHasErrors('visit');
    }

    public function test_no_visit_planned_logs_an_unplanned_one_without_location(): void
    {
        $token = $this->token();
        $this->as($this->exec)->post("/c/{$token}", [])->assertSessionHasErrors('reason');
        $this->as($this->exec)->post("/c/{$token}", ['reason' => 'NEARBY', 'accuracy' => 900, 'lat' => 1, 'lng' => 1])->assertSessionHas('status');
        $v = Activity::where('account_id', $this->sunrise->id)->sole();
        $this->assertSame(['NEARBY', 'QR', null], [$v->unplanned_reason, $v->check_in_method, $v->check_in_lat]);

        // someone this hospital is not for may not log a visit there
        $this->as($this->otherExec)->get("/c/{$token}")->assertInertia(fn (Assert $p) => $p->where('mayLog', false)->has('visits', 0));
        $this->as($this->otherExec)->post("/c/{$token}", ['reason' => 'NEARBY'])->assertForbidden();
        $this->as(User::factory()->role(Role::Admin)->create())->post("/c/{$token}", ['reason' => 'NEARBY'])->assertForbidden();
    }
}
