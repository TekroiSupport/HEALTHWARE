<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\SapPartner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $nsm;

    private User $rm;

    private Region $south;

    private Cluster $hyd;

    private Cluster $vjw;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        $this->south = Region::create(['name' => 'South']);
        $this->hyd = Cluster::create(['region_id' => $this->south->id, 'name' => 'Hyderabad']);
        $this->vjw = Cluster::create(['region_id' => $this->south->id, 'name' => 'Vijayawada']);
        $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Sys Admin']);
        $this->nsm = User::factory()->role(Role::Nsm)->create(['name' => 'Rajiv']);
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera Nair', 'mobile' => '+919800000001']);
        $this->rm->regions()->attach($this->south);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function newUser(array $o = [])
    {
        return $this->as($this->admin)->post('/admin/users', [...['name' => 'Anand Rao', 'email' => 'anand@hwpl.example', 'mobile' => '98480 12345', 'role' => 'EXEC',
            'manager_id' => $this->rm->id, 'sap_slp_code' => 173, 'clusters' => [$this->hyd->id]], ...$o]);
    }

    public function test_admin_only(): void
    {
        foreach (['/admin', '/admin/picklists', '/admin/audit'] as $url) {
            $this->as($this->nsm)->get($url)->assertForbidden();
            $this->as($this->admin)->get($url)->assertOk();
        }
        $this->as($this->nsm)->post('/admin/users', [])->assertForbidden();
        $this->as($this->admin)->get('/')->assertInertia(fn (Assert $p) => $p->where('nav.0.key', 'admin')->where('nav.0.href', '/admin'));
    }

    public function test_admin_creates_a_user_with_territory_and_a_one_time_password(): void
    {
        $this->newUser()->assertSessionHasNoErrors()->assertSessionHas('password');
        $u = User::where('email', 'anand@hwpl.example')->sole();
        $this->assertSame([Role::Exec, $this->rm->id, '+919848012345', 173, [$this->hyd->id]], [$u->role, $u->manager_id, $u->mobile, $u->sap_slp_code, $u->clusters()->pluck('clusters.id')->all()]);
        $this->assertTrue(Hash::check(session('password')['password'], $u->password), 'the password shown is the one that works');
        $log = AuditLog::sole();
        $this->assertSame(['created', 'User', 'Anand Rao', $this->admin->id], [$log->action, $log->kind, $log->target_label, $log->user_id]);
        $this->assertSame(['Hyderabad'], $log->new['clusters']);
        $this->assertSame('Sales Exec', $log->new['role']);
        $this->assertArrayNotHasKey('password', $log->new);

        // the rules of the hierarchy and territory
        $this->newUser(['email' => 'a@x.example', 'mobile' => '98480 12345'])->assertSessionHasErrors(['mobile' => 'Another user has this mobile number.']);
        $this->newUser(['email' => 'anand@hwpl.example'])->assertSessionHasErrors(['email' => 'Another user has this email.']);
        $this->newUser(['email' => 'b@x.example', 'mobile' => '12345'])->assertSessionHasErrors('mobile');
        $this->newUser(['email' => 'c@x.example', 'mobile' => '9848000003', 'manager_id' => null])->assertSessionHasErrors(['manager_id' => 'Sales Exec must report to a Regional Manager.']);
        $this->newUser(['email' => 'd@x.example', 'mobile' => '9848000004', 'manager_id' => $this->nsm->id])->assertSessionHasErrors('manager_id');
        $this->newUser(['email' => 'e@x.example', 'mobile' => '9848000005', 'clusters' => []])->assertSessionHasErrors(['clusters' => 'Choose the clusters they cover.']);
        $this->newUser(['email' => 'f@x.example', 'mobile' => '9848000006', 'role' => 'RM', 'manager_id' => $this->nsm->id, 'clusters' => []])->assertSessionHasErrors(['regions']);
        $this->newUser(['email' => 'g@x.example', 'mobile' => '9848000007', 'role' => 'RM', 'manager_id' => $this->nsm->id, 'clusters' => [], 'regions' => [$this->south->id]])->assertSessionHasNoErrors();
        $this->newUser(['email' => 'h@x.example', 'mobile' => '9848000008', 'role' => 'DEALER', 'dealer_card_code' => 'C99999', 'clusters' => []])->assertSessionHasErrors('dealer_card_code');
        SapPartner::create(['card_code' => 'C07554', 'name' => 'NEM Sales Desk', 'card_type' => 'C', 'group_code' => (int) config('crm.sap_dealer_group')]);
        $this->newUser(['email' => 'h@x.example', 'mobile' => '9848000008', 'role' => 'DEALER', 'dealer_card_code' => 'C07554', 'clusters' => []])->assertSessionHasNoErrors();
        $this->newUser(['email' => 'i@x.example', 'mobile' => '9848000009', 'role' => 'MASTER'])->assertSessionHasErrors('role');

        $this->as($this->admin)->get('/admin?role=EXEC')->assertInertia(fn (Assert $p) => $p->component('Admin/Users')->has('users', 1)->where('users.0.territory', 'Hyderabad')
            ->where('tiles.0.value', 6)->where('created', null));
    }

    public function test_admin_changes_and_switches_off_users_and_resets_passwords(): void
    {
        $this->newUser();
        $u = User::where('email', 'anand@hwpl.example')->sole();
        $data = fn (array $o = []) => [...['name' => 'Anand Rao', 'email' => 'anand@hwpl.example', 'mobile' => '9848012345', 'role' => 'EXEC', 'manager_id' => $this->rm->id,
            'clusters' => [$this->hyd->id, $this->vjw->id], 'active' => true], ...$o];

        $this->as($this->admin)->put("/admin/users/{$u->id}", $data())->assertSessionHasNoErrors();
        $this->assertCount(2, $u->clusters()->get());
        $this->assertSame([['Hyderabad'], ['Hyderabad', 'Vijayawada']], [AuditLog::latest('id')->first()->old['clusters'], AuditLog::latest('id')->first()->new['clusters']]);
        $this->as($this->admin)->put("/admin/users/{$u->id}", $data())->assertSessionHasNoErrors();
        $this->assertSame(2, AuditLog::count(), 'nothing changed, nothing written');

        // an RM with people under them is not switched off, nor made a Sales Exec
        $rmData = ['name' => 'Meera Nair', 'email' => $this->rm->email, 'mobile' => '9800000001', 'role' => 'RM', 'manager_id' => $this->nsm->id, 'regions' => [$this->south->id]];
        $this->as($this->admin)->put("/admin/users/{$this->rm->id}", [...$rmData, 'active' => false])->assertSessionHasErrors(['active' => '1 active person reports to this user. Give them another manager first.']);
        $this->as($this->admin)->put("/admin/users/{$this->rm->id}", [...$rmData, 'role' => 'EXEC', 'manager_id' => $this->rm->id, 'clusters' => [$this->hyd->id], 'regions' => []])->assertSessionHasErrors('manager_id');
        // Admin cannot lock themselves out
        $this->as($this->admin)->put("/admin/users/{$this->admin->id}", ['name' => 'Sys Admin', 'email' => $this->admin->email, 'mobile' => '9800000009', 'role' => 'ADMIN', 'active' => false])
            ->assertSessionHasErrors(['active' => 'You cannot switch yourself off.']);

        // switched off: signed out, cannot use the app
        DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $u->id, 'payload' => 'x', 'last_activity' => time()]);
        $this->as($this->admin)->put("/admin/users/{$u->id}", $data(['active' => false]))->assertSessionHasNoErrors();
        $this->assertFalse($u->fresh()->active);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $u->id)->count());
        $this->assertSame('switched off', AuditLog::latest('id')->first()->action);
        $this->as($u->fresh())->get('/')->assertRedirect();
        $this->as($this->admin)->get('/admin')->assertInertia(fn (Assert $p) => $p->has('users', 3)); // the active ones: Admin, the NSM, the RM
        $this->as($this->admin)->get('/admin?show=off')->assertInertia(fn (Assert $p) => $p->has('users', 1)->where('users.0.name', 'Anand Rao'));

        // a new password: shown once, the old one stops, audited without the value
        $old = $u->fresh()->password;
        $this->as($this->admin)->post("/admin/users/{$u->id}/password")->assertSessionHas('password');
        $this->assertNotSame($old, $u->fresh()->password);
        $this->assertTrue(Hash::check(session('password')['password'], $u->fresh()->password));
        $log = AuditLog::latest('id')->first();
        $this->assertSame(['password reset', null, null], [$log->action, $log->old, $log->new]);
        $this->as($this->admin)->post("/admin/users/{$this->admin->id}/password")->assertStatus(422);
    }

    public function test_picklists_and_the_audit_log(): void
    {
        $this->as($this->admin)->post('/admin/picklists', ['list' => 'unplanned_visit_reason', 'label' => 'Tender pre-bid meeting'])->assertSessionHasNoErrors();
        $this->assertContains(['code' => 'TENDER_PRE_BID_MEETING', 'label' => 'Tender pre-bid meeting'], Lookup::options(LookupList::UnplannedVisitReason));
        $this->as($this->admin)->post('/admin/picklists', ['list' => 'unplanned_visit_reason', 'label' => 'nearby'])->assertSessionHasErrors('label');
        $this->as($this->admin)->post('/admin/picklists', ['list' => 'library_type', 'label' => 'Poster'])->assertStatus(422);
        $this->as($this->admin)->post('/admin/picklists', ['list' => 'no_such_list', 'label' => 'x'])->assertSessionHasErrors('list');

        $nearby = Lookup::where(['list' => 'unplanned_visit_reason', 'code' => 'NEARBY'])->sole();
        $this->as($this->admin)->put("/admin/picklists/{$nearby->id}", ['label' => 'Was nearby', 'sort' => 5, 'active' => false])->assertSessionHasNoErrors();
        $this->assertNotContains('NEARBY', array_column(Lookup::options(LookupList::UnplannedVisitReason), 'code'), 'retired: no longer offered');
        $this->assertSame('retired', AuditLog::latest('id')->first()->action);
        $this->as($this->admin)->put("/admin/picklists/{$nearby->id}", ['label' => 'Was nearby', 'sort' => 5, 'active' => true]);
        $this->assertSame('restored', AuditLog::latest('id')->first()->action);
        $none = Lookup::where(['list' => 'next_action', 'code' => 'NONE'])->sole();
        $this->as($this->admin)->put("/admin/picklists/{$none->id}", ['label' => 'Nothing', 'sort' => 1, 'active' => false])->assertSessionHasErrors('active');
        $this->as($this->admin)->put("/admin/picklists/{$none->id}", ['label' => 'Nothing more', 'sort' => 1, 'active' => true])->assertSessionHasNoErrors(); // renaming is fine
        // seeding again never undoes Admin's edits
        Lookup::seedDefaults();
        $this->assertSame('Nothing more', $none->fresh()->label);

        $this->as($this->admin)->get('/admin/picklists?list=next_action')->assertInertia(fn (Assert $p) => $p->component('Admin/Picklists')->where('list.title', 'Next action')
            ->where('items', fn ($i) => collect($i)->firstWhere('code', 'NONE')['locked'] === true && collect($i)->firstWhere('code', 'OTHER')['locked'] === false));

        // the tiles and the log
        $acc = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
        Account::forceCreate(['company' => 'HWPL', 'name' => 'Ruby', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id, 'sap_card_code' => 'C1']);
        $d = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. K', 'specialty' => 'UROLOGY']);
        Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. L', 'specialty' => 'UROLOGY']);
        DoctorConsent::create(['doctor_id' => $d->id, 'channel' => 'whatsapp', 'granted' => true, 'source' => 'WRITTEN', 'recorded_at' => now()]);
        $this->as($this->admin)->get('/admin/audit?kind=Picklist')->assertInertia(fn (Assert $p) => $p->component('Admin/Audit')->has('rows', 4)
            ->where('rows.0.target', 'Next action: Nothing more')->where('rows.0.detail', 'label: None → Nothing more · sort: 60 → 1')->where('rows.0.who', 'Sys Admin')
            ->where('tiles.1.value', 2)->where('tiles.1.sub', '1 not verified')->where('tiles.2.sub', '50% with consent')->where('tiles.3.value', 'never')->where('tiles.4.value', 4)
            ->where('kinds', ['Picklist']));
    }
}
