<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\ReportSubscription;
use App\Models\User;
use App\Notifications\ReportReady;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportPushTest extends TestCase
{
    use RefreshDatabase;

    private User $rm;

    private User $exec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 07:10:00');   // a Monday
        Storage::fake('local');
        Lookup::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_subscribing_and_stopping(): void
    {
        $this->as($this->rm)->post('/reports/R10/subscribe?region=1&period=2026-11', ['frequency' => 'weekly'])->assertSessionHas('status', 'R10 will come to you weekly, on Monday, in the app, as an Excel file.');
        $this->as($this->rm)->post('/reports/R10/subscribe', ['frequency' => 'hourly'])->assertSessionHasErrors('frequency');
        $this->as($this->exec)->post('/reports/R06/subscribe', ['frequency' => 'daily'])->assertForbidden();   // not a report the Exec may run
        $s = ReportSubscription::sole();
        $this->assertSame(['region' => 1], $s->filters, 'the filters are kept; the period follows the frequency');

        $this->as($this->rm)->get('/reports')->assertInertia(fn (Assert $p) => $p->has('subscriptions', 1)->where('subscriptions.0.code', 'R10'));
        $this->as($this->exec)->delete("/report-subscriptions/{$s->id}")->assertNotFound();   // someone else's
        $this->as($this->rm)->delete("/report-subscriptions/{$s->id}")->assertSessionHas('status', 'Stopped.');
        $this->assertSame(0, ReportSubscription::count());
    }

    public function test_due_reports_are_pushed_as_excel_with_a_notification(): void
    {
        $weekly = ReportSubscription::create(['user_id' => $this->rm->id, 'code' => 'R22', 'frequency' => 'weekly']);
        $monthly = ReportSubscription::create(['user_id' => $this->rm->id, 'code' => 'R10', 'frequency' => 'monthly']);
        $lost = ReportSubscription::create(['user_id' => $this->exec->id, 'code' => 'R06', 'frequency' => 'daily']);   // the role no longer allows it

        $this->artisan('crm:push-reports')->expectsOutput('Sent 1 reports.')->assertSuccessful();
        $this->assertNotNull($weekly->fresh()->last_sent_at);
        $this->assertNull($monthly->fresh()->last_sent_at, 'monthly goes on the 1st');
        $this->assertNull($lost->fresh()->last_sent_at);

        $push = DB::table('report_pushes')->sole();
        Storage::disk('local')->assertExists($push->file);
        $this->assertSame('R22 Activity report 2026-12.xlsx', $push->file_name);
        $note = $this->rm->notifications()->sole();
        $this->assertSame(ReportReady::class, $note->type);
        $this->assertSame(['title' => 'R22 Activity report', 'body' => 'Dec 2026 · Excel file', 'url' => "/report-pushes/{$push->id}"], $note->data);

        $this->as($this->rm)->get("/report-pushes/{$push->id}")->assertOk()->assertDownload('R22 Activity report 2026-12.xlsx');
        $this->as($this->exec)->get("/report-pushes/{$push->id}")->assertNotFound();

        $this->artisan('crm:push-reports')->expectsOutput('Sent 0 reports.');   // not twice a day

        // the 1st: the monthly one covers the month that ended
        $this->travelTo('2027-01-01 07:10:00');
        $this->artisan('crm:push-reports')->assertSuccessful();
        $this->assertSame('R10 Prospect staging A to F 2026-12.xlsx', DB::table('report_pushes')->where('report_subscription_id', $monthly->id)->value('file_name'));
        // after 90 days the files go
        $this->travelTo('2027-04-15 07:10:00');
        $this->artisan('crm:push-reports')->assertSuccessful();
        Storage::disk('local')->assertMissing($push->file);
    }
}
