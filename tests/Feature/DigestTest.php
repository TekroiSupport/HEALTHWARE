<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Message;
use App\Models\Region;
use App\Models\User;
use App\Notifications\DailyDigest;
use App\Services\Digests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DigestTest extends TestCase
{
    use RefreshDatabase;

    private User $rm;

    private User $exec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 07:30:00');
        Lookup::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->rm = User::factory()->role(Role::Rm)->create(['name' => 'Meera']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand', 'email' => 'anand@example.com']);
        $this->exec->clusters()->attach($hyd);
        $acc = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id, 'owner_id' => $this->exec->id]);
        $act = fn (string $at, string $status, string $subject, ?string $done = null) => Activity::forceCreate(['company' => 'HWPL', 'type' => 'CALL', 'subject' => $subject,
            'starts_at' => $at, 'status' => $status, 'completed_at' => $done, 'account_id' => $acc->id, 'owner_id' => $this->exec->id]);
        $act('2026-12-15 10:00:00', 'PLANNED', 'Dr. Rao about the tower');
        $act('2026-12-15 15:30:00', 'PLANNED', 'Dr. Iyer');
        $act('2026-12-12 11:00:00', 'PLANNED', 'Forgotten');
        $act('2026-12-14 11:00:00', 'COMPLETED', 'Done yesterday', '2026-12-14 11:30:00');
        $act('2026-12-13 11:00:00', 'COMPLETED', 'Done before', '2026-12-13 11:30:00');
        Lead::create(['company' => 'HWPL', 'contact_name' => 'Dr. X', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY', 'hospital_name' => 'H', 'city' => 'Hyderabad',
            'cluster_id' => $hyd->id, 'product_interest' => 'BK_ULTRASOUND', 'source' => 'WEBSITE', 'status' => 'ASSIGNED', 'owner_id' => $this->exec->id, 'assigned_at' => '2026-12-14 16:00:00']);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_each_person_gets_their_day_and_managers_their_team(): void
    {
        Notification::fake();
        User::factory()->role(Role::Exec)->create();                               // nothing to say: nothing sent
        User::factory()->role(Role::Admin)->create();
        $off = User::factory()->role(Role::Exec)->create(['digest' => false]);
        Activity::forceCreate(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'x', 'starts_at' => '2026-12-15 09:00:00', 'status' => 'PLANNED', 'owner_id' => $off->id]);

        $this->assertSame(2, app(Digests::class)->sendAll());
        Notification::assertSentTo($this->exec, DailyDigest::class, fn (DailyDigest $n) => $n->title === 'Your day · Tue 15 Dec' && $n->lines === [
            'Today: 2 activities — 10:00 Call: Dr. Rao about the tower; 15:30 Call: Dr. Iyer',
            'Overdue: 1 activity to complete or reschedule',
            'Yesterday: 1 activity done, 1 new lead assigned to you',
        ]);
        Notification::assertSentTo($this->rm, DailyDigest::class, fn (DailyDigest $n) => $n->lines === ['Your team: 1 activity overdue']);
        Notification::assertNotSentTo($off, DailyDigest::class);
    }

    public function test_it_comes_by_email_too_when_chosen_and_can_be_switched_off(): void
    {
        $this->exec->update(['notify_email' => true]);
        app(Digests::class)->sendAll();
        $m = Message::where('recipient_id', $this->exec->id)->sole();
        $this->assertSame('Your day · Tue 15 Dec', $m->subject);
        $this->assertStringContainsString("Today: 2 activities — 10:00 Call: Dr. Rao about the tower; 15:30 Call: Dr. Iyer\nOverdue: 1 activity", $m->body);

        $this->as($this->exec)->get('/')->assertInertia(fn (Assert $p) => $p->where('digest', true));
        $this->as($this->exec)->put('/my-notifications/digest', ['on' => false])->assertSessionHas('status', 'Daily digest off.');
        $this->assertFalse($this->exec->refresh()->digest);
        $this->as($this->exec)->get('/my-notifications')->assertInertia(fn (Assert $p) => $p->where('digest', ['on' => false, 'time' => '07:30', 'available' => true]));
        $this->as($this->exec)->put('/my-notifications/digest', ['on' => true])->assertSessionHas('status', 'Daily digest on: each morning at 07:30.');
    }
}
