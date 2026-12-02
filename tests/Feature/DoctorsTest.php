<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

class DoctorsTest extends TestCase
{
    use RefreshDatabase;

    private Cluster $hyderabad;

    private Cluster $pune;

    private User $nsm;

    private User $rmSouth;

    private User $execHyd;

    private User $execPune;

    private Account $sunrise;

    private Account $ruby;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $this->hyderabad = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rmSouth = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rmSouth->regions()->attach($south);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execHyd = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id, 'name' => 'Anand Rao']);
        $this->execHyd->clusters()->attach($this->hyderabad);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id]);
        $this->execPune->clusters()->attach($this->pune);

        $this->sunrise = $this->account('Sunrise', $this->hyderabad);
        $this->ruby = $this->account('Ruby Hall', $this->pune);
    }

    private function account(string $name, Cluster $cluster): Account
    {
        return Account::forceCreate([
            'company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => '1 Road',
            'city' => $cluster->name, 'cluster_id' => $cluster->id,
        ]);
    }

    private function doctor(string $name, Account $primary, array $extra = []): Doctor
    {
        $d = Doctor::forceCreate(array_merge(['company' => 'HWPL', 'name' => $name, 'specialty' => 'UROLOGY'], $extra));
        $d->accounts()->attach($primary->id, ['is_primary' => true]);

        return $d;
    }

    private function consent(Doctor $d, string $channel, bool $granted, string $when): void
    {
        DoctorConsent::create(['doctor_id' => $d->id, 'channel' => $channel, 'granted' => $granted, 'source' => 'WRITTEN', 'recorded_at' => $when]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    /**
     * @return list<string>
     */
    private function listed(User $user, string $query = ''): array
    {
        $names = [];
        $this->as($user)->get('/doctors'.$query)->assertOk()->assertInertia(function (Assert $page) use (&$names) {
            $page->component('Doctors/Index');
            $names = array_column($page->toArray()['props']['doctors']['data'], 'name');
        });

        return $names;
    }

    public function test_an_exec_sees_doctors_at_their_accounts(): void
    {
        $this->doctor('Dr. Kavitha Reddy', $this->sunrise);
        $this->doctor('Dr. Rohit Hegde', $this->ruby);

        $this->assertSame(['Dr. Kavitha Reddy'], $this->listed($this->execHyd));
        $this->assertSame(['Dr. Rohit Hegde'], $this->listed($this->execPune));
        $this->as($this->execHyd)->get('/doctors/'.Doctor::where('name', 'Dr. Rohit Hegde')->value('id'))->assertNotFound();
    }

    public function test_a_doctor_at_two_hospitals_is_seen_from_both(): void
    {
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);
        $d->accounts()->attach($this->ruby->id, ['is_primary' => false]);

        $this->assertSame(['Dr. Kavitha Reddy'], $this->listed($this->execPune));
        $this->as($this->execPune)->get("/doctors/{$d->id}")->assertInertia(fn (Assert $p) => $p
            ->where('doctor.hospitals.0.name', 'Sunrise')
            ->where('doctor.hospitals.0.primary', true)
            ->where('doctor.hospitals.0.visible', false) // not his account: shown, not linked
            ->where('doctor.hospitals.1.visible', true));
    }

    public function test_managers_first_see_one_card_per_cluster(): void
    {
        $a = $this->doctor('Dr. A', $this->sunrise, ['kol_level' => 'NATIONAL']);
        $b = $this->doctor('Dr. B', $this->sunrise);
        $this->doctor('Dr. C', $this->ruby);
        $this->consent($a, 'whatsapp', true, '2026-03-01');
        $this->consent($b, 'whatsapp', true, '2026-03-01');
        $this->consent($b, 'whatsapp', false, '2026-10-01'); // withdrew

        $this->as($this->rmSouth)->get('/doctors')->assertInertia(fn (Assert $p) => $p
            ->component('Doctors/Clusters')
            ->where('total', 2)
            ->has('clusters', 1)
            ->where('clusters.0.name', 'Hyderabad')
            ->where('clusters.0.execs', ['Anand Rao'])
            ->where('clusters.0.doctors', 2)
            ->where('clusters.0.kols', 1)
            ->where('clusters.0.whatsappPercent', 50));

        $this->as($this->nsm)->get('/doctors')->assertInertia(fn (Assert $p) => $p->has('clusters', 2)->where('total', 3));
        $this->assertSame(['Dr. C'], $this->listed($this->nsm, "?cluster={$this->pune->id}"));
    }

    public function test_filters_and_search(): void
    {
        $a = $this->doctor('Dr. Kavitha Reddy', $this->sunrise, ['kol_level' => 'NATIONAL', 'mobile' => '+919848012345']);
        $b = $this->doctor('Dr. Suresh Babu', $this->sunrise);
        $this->consent($b, 'whatsapp', true, '2026-03-01');

        $this->assertSame(['Dr. Kavitha Reddy'], $this->listed($this->execHyd, '?filter=kol'));
        $this->assertSame(['Dr. Suresh Babu'], $this->listed($this->execHyd, '?filter=whatsapp'));
        $this->assertSame(['Dr. Suresh Babu'], $this->listed($this->execHyd, '?q=sure'));
        $this->assertSame(['Dr. Kavitha Reddy'], $this->listed($this->execHyd, '?q=98480%2012345'));
    }

    public function test_add_a_doctor_at_an_account(): void
    {
        $this->as($this->execHyd)->post("/accounts/{$this->sunrise->id}/doctors", [
            'name' => 'kavitha reddy', 'specialty' => 'UROLOGY', 'mobile' => '98480 12345', 'designation' => 'HOD Urology',
        ])->assertSessionHasNoErrors();

        $d = Doctor::sole();
        $this->assertSame('Dr. kavitha reddy', $d->name);
        $this->assertSame('+919848012345', $d->mobile);
        $this->assertSame($this->execHyd->id, $d->created_by);
        $this->assertTrue((bool) $d->accounts()->sole()->pivot->is_primary);
        $this->assertSame('HOD Urology', $d->accounts()->sole()->pivot->designation);
    }

    public function test_dr_prefix_is_not_doubled_and_names_starting_with_dr_are_kept(): void
    {
        $this->as($this->execHyd)->post("/accounts/{$this->sunrise->id}/doctors", ['name' => 'DR. Priya Menon', 'specialty' => 'UROLOGY']);
        $this->as($this->execHyd)->post("/accounts/{$this->sunrise->id}/doctors", ['name' => 'Drishti Rao', 'specialty' => 'UROLOGY']);

        $this->assertSame(['Dr. Drishti Rao', 'Dr. Priya Menon'], Doctor::orderBy('name')->pluck('name')->all());
    }

    public function test_a_known_mobile_offers_to_link_the_existing_doctor(): void
    {
        $existing = $this->doctor('Dr. Kavitha Reddy', $this->ruby, ['mobile' => '+919848012345']);

        $this->as($this->execHyd)->post("/accounts/{$this->sunrise->id}/doctors", ['name' => 'K Reddy', 'specialty' => 'UROLOGY', 'mobile' => '09848012345'])
            ->assertSessionHas('existingDoctor', fn ($d) => $d['name'] === 'Dr. Kavitha Reddy' && $d['hospital'] === 'Ruby Hall');
        $this->assertSame(1, Doctor::count());

        $this->as($this->execHyd)->post("/accounts/{$this->sunrise->id}/doctors/link", ['mobile' => '9848012345', 'designation' => 'Visiting'])
            ->assertSessionHas('status', 'Dr. Kavitha Reddy linked to Sunrise.');
        $this->assertSame(['Ruby Hall', 'Sunrise'], $existing->accounts()->orderBy('name')->pluck('name')->all());
        $this->assertFalse((bool) $existing->accounts()->where('accounts.id', $this->sunrise->id)->sole()->pivot->is_primary);

        $this->as($this->execHyd)->post("/accounts/{$this->sunrise->id}/doctors/link", ['mobile' => '9000000000'])
            ->assertSessionHasErrors(['mobile' => 'No doctor has this mobile number.']);
    }

    public function test_unlink_keeps_at_least_one_hospital_and_moves_primary(): void
    {
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);

        $this->as($this->execHyd)->delete("/accounts/{$this->sunrise->id}/doctors/{$d->id}")
            ->assertSessionHasErrors(['doctor' => 'A doctor needs at least one hospital. Link the other hospital first.']);

        $d->accounts()->attach($this->ruby->id, ['is_primary' => false]);
        $this->as($this->execHyd)->delete("/accounts/{$this->sunrise->id}/doctors/{$d->id}")->assertSessionHasNoErrors();

        $this->assertSame('Ruby Hall', $d->accounts()->sole()->name);
        $this->assertTrue((bool) $d->accounts()->sole()->pivot->is_primary);
    }

    public function test_change_the_primary_hospital(): void
    {
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);
        $d->accounts()->attach($this->ruby->id, ['is_primary' => false]);

        $this->as($this->execHyd)->post("/doctors/{$d->id}/primary/{$this->ruby->id}")->assertSessionHasNoErrors();

        $this->assertSame(['Ruby Hall'], $d->accounts()->wherePivot('is_primary', true)->pluck('name')->all());
    }

    public function test_edit_refuses_a_mobile_that_belongs_to_another_doctor(): void
    {
        $this->doctor('Dr. Other', $this->sunrise, ['mobile' => '+919000000001']);
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);

        $this->as($this->execHyd)->put("/doctors/{$d->id}", ['name' => 'Dr. Kavitha Reddy', 'specialty' => 'UROLOGY', 'mobile' => '9000000001'])
            ->assertSessionHasErrors(['mobile' => 'This mobile belongs to Dr. Other.']);
    }

    public function test_consent_is_a_history_and_the_latest_decides(): void
    {
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);
        $url = "/doctors/{$d->id}/consents";

        $this->as($this->execHyd)->post($url, ['channel' => 'whatsapp', 'granted' => true, 'source' => 'WRITTEN'])
            ->assertSessionHas('status', 'Consent for WhatsApp recorded.');
        $this->travel(1)->days();
        $this->as($this->execHyd)->post($url, ['channel' => 'whatsapp', 'granted' => false, 'source' => 'WITHDRAWN_BY_DOCTOR'])
            ->assertSessionHas('status', 'Withdrawal for WhatsApp recorded.');

        $this->assertSame(2, $d->consents()->count(), 'nothing is overwritten');
        $this->as($this->execHyd)->get("/doctors/{$d->id}")->assertInertia(fn (Assert $p) => $p
            ->where('doctor.whatsapp', false)
            ->has('doctor.consentHistory', 2)
            ->where('doctor.consentHistory.0.granted', false)
            ->where('doctor.consentHistory.0.by', 'Anand Rao'));

        $this->as($this->execHyd)->post($url, ['channel' => 'sms', 'granted' => true, 'source' => 'OTHER'])
            ->assertSessionHasErrors(['channel', 'remarks']);
    }

    public function test_consent_records_cannot_be_changed_or_deleted(): void
    {
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);
        $this->consent($d, 'email', true, '2026-03-01');
        $c = $d->consents()->sole();

        try {
            $c->update(['granted' => false]);
            $this->fail('update allowed');
        } catch (LogicException) {
        }
        try {
            $c->delete();
            $this->fail('delete allowed');
        } catch (LogicException) {
        }
        $this->assertTrue($c->refresh()->granted);
    }

    public function test_admin_can_look_but_not_change(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise);

        $this->as($admin)->get("/doctors/{$d->id}")->assertOk();
        $this->as($admin)->post("/accounts/{$this->sunrise->id}/doctors", ['name' => 'X', 'specialty' => 'UROLOGY'])->assertForbidden();
        $this->as($admin)->post("/doctors/{$d->id}/consents", ['channel' => 'email', 'granted' => true, 'source' => 'WRITTEN'])->assertForbidden();
        $this->as($admin)->put("/doctors/{$d->id}", ['name' => 'X', 'specialty' => 'UROLOGY'])->assertForbidden();
    }

    public function test_another_teams_doctor_cannot_be_changed(): void
    {
        $d = $this->doctor('Dr. Rohit Hegde', $this->ruby);

        $this->as($this->execHyd)->put("/doctors/{$d->id}", ['name' => 'X', 'specialty' => 'UROLOGY'])->assertNotFound();
        $this->as($this->execHyd)->post("/doctors/{$d->id}/consents", ['channel' => 'email', 'granted' => true, 'source' => 'WRITTEN'])->assertNotFound();
        $this->as($this->execHyd)->post("/accounts/{$this->ruby->id}/doctors", ['name' => 'X', 'specialty' => 'UROLOGY'])->assertNotFound();
    }

    public function test_the_account_page_lists_its_doctors_with_consent(): void
    {
        $d = $this->doctor('Dr. Kavitha Reddy', $this->sunrise, ['kol_level' => 'REGIONAL']);
        $this->consent($d, 'email', true, '2026-03-01');

        $this->as($this->execHyd)->get("/accounts/{$this->sunrise->id}")->assertInertia(fn (Assert $p) => $p
            ->where('doctors.0.name', 'Dr. Kavitha Reddy')
            ->where('doctors.0.kol', true)
            ->where('doctors.0.email', true)
            ->where('doctors.0.whatsapp', false));
    }
}
