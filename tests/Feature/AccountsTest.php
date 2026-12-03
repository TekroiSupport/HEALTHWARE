<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccountsTest extends TestCase
{
    use RefreshDatabase;

    private Cluster $hyderabad;

    private Cluster $chennai;

    private Cluster $pune;

    private User $nsm;

    private User $rmSouth;

    private User $rmWest;

    private User $execHyd;

    private User $execPune;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $this->hyderabad = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->chennai = Cluster::create(['region_id' => $south->id, 'name' => 'Chennai']);
        $this->pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        DB::table('pin_cluster_map')->insert(['pin' => '500034', 'cluster_id' => $this->hyderabad->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rmSouth = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rmSouth->regions()->attach($south);
        $this->rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rmWest->regions()->attach($west);
        $this->execHyd = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmSouth->id, 'name' => 'Anand Rao']);
        $this->execHyd->clusters()->attach($this->hyderabad);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rmWest->id]);
        $this->execPune->clusters()->attach($this->pune);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function account(string $name, Cluster $cluster, ?User $owner, array $extra = []): Account
    {
        return Account::forceCreate(array_merge([
            'company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => '1 Road',
            'city' => $cluster->name, 'cluster_id' => $cluster->id, 'owner_id' => $owner?->id,
        ], $extra));
    }

    /**
     * @return array<string, mixed>
     */
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Lotus Hospital', 'classification' => 'CORPORATE', 'address' => '12 Road No. 1',
            'area' => 'Banjara Hills', 'city' => 'Hyderabad', 'state' => 'TS', 'pin' => '500034',
            'phone' => '040 2345 6789', 'gstin' => '36AABCL1234B1ZB', 'beds' => 120, 'ots' => 4,
        ], $overrides);
    }

    /**
     * @return list<string>
     */
    private function listed(User $user, string $query = ''): array
    {
        $names = [];
        $this->as($user)->get('/accounts'.$query)->assertOk()->assertInertia(function (Assert $page) use (&$names) {
            $page->component('Accounts/Index');
            $names = array_column($page->toArray()['props']['accounts']['data'], 'name');
        });
        sort($names);

        return $names;
    }

    public function test_who_sees_which_accounts(): void
    {
        $this->account('Sunrise', $this->hyderabad, $this->rmSouth);     // Hyderabad cluster
        $this->account('Meridian', $this->chennai, $this->execHyd);      // owned by Anand outside his cluster
        $this->account('Apollo Chennai', $this->chennai, null);          // South, nobody's
        $this->account('Ruby Hall', $this->pune, $this->execPune);       // West

        $this->assertSame(['Meridian', 'Sunrise'], $this->listed($this->execHyd));
        $this->assertSame(['Ruby Hall'], $this->listed($this->execPune));
        $this->assertSame(['Apollo Chennai', 'Meridian', 'Sunrise'], $this->listed($this->rmSouth));
        $this->assertSame(['Apollo Chennai', 'Meridian', 'Ruby Hall', 'Sunrise'], $this->listed($this->nsm));
        $this->assertSame(['Apollo Chennai', 'Meridian', 'Ruby Hall', 'Sunrise'], $this->listed(User::factory()->role(Role::Admin)->create()));
        // a dealer is kept in the dealer portal: accounts are refused, not merely empty
        $this->as(User::factory()->role(Role::Dealer)->create())->get('/accounts')->assertForbidden();
    }

    public function test_another_teams_account_is_not_found(): void
    {
        $ruby = $this->account('Ruby Hall', $this->pune, $this->execPune);

        $this->as($this->execHyd)->get("/accounts/{$ruby->id}")->assertNotFound();
        $this->as($this->execHyd)->get("/accounts/{$ruby->id}/edit")->assertNotFound();
        $this->as($this->execHyd)->put("/accounts/{$ruby->id}", $this->valid())->assertNotFound();
        $this->as($this->rmWest)->get("/accounts/{$ruby->id}")->assertOk();
    }

    public function test_filters_and_search(): void
    {
        $this->account('Sunrise', $this->hyderabad, $this->execHyd, ['tag' => 'KEY']);
        $this->account('District Hospital', $this->hyderabad, $this->rmSouth, ['classification' => 'GOVERNMENT', 'sap_card_code' => 'C20177']);
        $this->account('Meridian', $this->chennai, $this->execHyd);

        $this->assertSame(['Meridian', 'Sunrise'], $this->listed($this->execHyd, '?filter=mine'));
        $this->assertSame(['District Hospital', 'Sunrise'], $this->listed($this->execHyd, '?filter=cluster'));
        $this->assertSame(['Sunrise'], $this->listed($this->execHyd, '?filter=key'));
        $this->assertSame(['District Hospital'], $this->listed($this->execHyd, '?filter=government'));
        $this->assertSame(['Meridian'], $this->listed($this->execHyd, '?q=meri'));
        $this->assertSame(['District Hospital'], $this->listed($this->execHyd, '?q=C20177'));
    }

    public function test_create_takes_the_cluster_from_the_pin_and_the_creator_owns_it(): void
    {
        $this->as($this->execHyd)->post('/accounts', $this->valid())->assertRedirect();

        $a = Account::sole();
        $this->assertSame($this->hyderabad->id, $a->cluster_id);
        $this->assertSame($this->execHyd->id, $a->owner_id);
        $this->assertSame($this->execHyd->id, $a->created_by);
        $this->assertSame('36AABCL1234B1ZB', $a->gstin);
        $this->assertNull($a->sap_card_code, 'the SAP code is never set from a screen');
    }

    public function test_state_is_sap_s_code_and_must_match_the_gstin(): void
    {
        $this->as($this->execHyd)->post('/accounts', $this->valid(['state' => 'Telangana']))
            ->assertSessionHasErrors(['state' => 'Choose the state from the list.']);
        $this->as($this->execHyd)->post('/accounts', $this->valid(['state' => 'KT']))
            ->assertSessionHasErrors(['gstin' => 'This GSTIN is not from Karnataka. Check the state or the GSTIN.']);

        // no state given: it comes from the GSTIN
        $this->as($this->execHyd)->post('/accounts', $this->valid(['state' => '']))->assertSessionHasNoErrors();
        $this->assertSame('TS', Account::sole()->state);

        $this->as($this->execHyd)->get('/accounts/new')->assertInertia(fn (Assert $p) => $p->where('options.states.0', ['code' => 'AP', 'label' => 'Andhra Pradesh']));
        $this->as($this->execHyd)->get('/accounts/'.Account::sole()->id)->assertInertia(fn (Assert $p) => $p->where('account.state', 'Telangana'));
    }

    public function test_an_unknown_pin_asks_for_the_cluster(): void
    {
        $this->as($this->execHyd)->post('/accounts', $this->valid(['pin' => '560001', 'city' => 'Bengaluru']))
            ->assertSessionHasErrors(['cluster_id' => 'The PIN code is not in the territory list yet: choose the cluster.']);

        $this->as($this->execHyd)->post('/accounts', $this->valid(['pin' => '560001', 'city' => 'Bengaluru', 'cluster_id' => $this->chennai->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->chennai->id, Account::sole()->cluster_id);
    }

    public function test_bad_pin_gstin_and_dropdown_values_are_refused(): void
    {
        $this->as($this->execHyd)->post('/accounts', $this->valid(['pin' => '05003', 'gstin' => 'ABC', 'classification' => 'Corporate', 'tag' => 'VIP']))
            ->assertSessionHasErrors(['pin', 'gstin', 'classification', 'tag']);
        $this->assertSame(0, Account::count());
    }

    public function test_a_possible_duplicate_needs_a_reason(): void
    {
        $existing = $this->account('Lotus Hospitals Pvt Ltd', $this->pune, $this->execPune, ['city' => 'Hyderabad']);

        $this->as($this->execHyd)->post('/accounts', $this->valid(['gstin' => null, 'phone' => null]))
            ->assertRedirect()
            ->assertSessionHas('duplicates', fn ($d) => $d[0]['id'] === $existing->id
                && $d[0]['reasons'] === ['Same name in the same city']
                && $d[0]['owner'] === $this->execPune->name);
        $this->assertSame(1, Account::count());

        $this->as($this->execHyd)->post('/accounts', $this->valid(['gstin' => null, 'phone' => null, 'duplicate_reason' => 'Different hospital: Lotus Children\'s, Lakdikapul']))
            ->assertRedirect();
        $this->assertSame(2, Account::count());
        $this->assertSame("Different hospital: Lotus Children's, Lakdikapul", Account::latest('id')->first()->duplicate_reason);
    }

    public function test_gstin_and_phone_match_across_cities(): void
    {
        $this->account('SMH', $this->chennai, null, ['gstin' => '36AABCL1234B1ZB']);
        $this->account('Other', $this->chennai, null, ['phone' => '+91 40 23456789']);

        $this->as($this->execHyd)->post('/accounts', $this->valid())
            ->assertSessionHas('duplicates', fn ($d) => count($d) === 2);
    }

    public function test_admin_cannot_create_or_change_accounts(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        $a = $this->account('Sunrise', $this->hyderabad, null);

        $this->as($admin)->get('/accounts/new')->assertForbidden();
        $this->as($admin)->post('/accounts', $this->valid())->assertForbidden();
        $this->as($admin)->put("/accounts/{$a->id}", $this->valid())->assertForbidden();
        $this->as($admin)->post("/accounts/{$a->id}/departments", ['specialty' => 'UROLOGY'])->assertForbidden();
        $this->as($admin)->get("/accounts/{$a->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('canEdit', false));
    }

    public function test_an_exec_cannot_move_an_account_to_another_cluster(): void
    {
        $a = $this->account('Sunrise', $this->hyderabad, $this->execHyd);

        $this->as($this->execHyd)->put("/accounts/{$a->id}", $this->valid(['cluster_id' => $this->chennai->id]))
            ->assertSessionHasErrors(['cluster_id' => 'Moving an account to another cluster moves it to another team. Ask your Regional Manager.']);
        $this->assertSame($this->hyderabad->id, $a->refresh()->cluster_id);

        // other edits are fine
        $this->as($this->execHyd)->put("/accounts/{$a->id}", $this->valid(['cluster_id' => $this->hyderabad->id, 'beds' => 300]))
            ->assertSessionHasNoErrors();
        $this->assertSame(300, $a->refresh()->beds);
    }

    public function test_an_rm_moves_accounts_within_their_regions_and_the_nsm_anywhere(): void
    {
        $a = $this->account('Sunrise', $this->hyderabad, $this->execHyd);

        $this->as($this->rmSouth)->put("/accounts/{$a->id}", $this->valid(['cluster_id' => $this->chennai->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->chennai->id, $a->refresh()->cluster_id);

        $this->as($this->rmSouth)->put("/accounts/{$a->id}", $this->valid(['cluster_id' => $this->pune->id]))->assertSessionHasErrors('cluster_id');

        $this->as($this->nsm)->put("/accounts/{$a->id}", $this->valid(['cluster_id' => $this->pune->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->pune->id, $a->refresh()->cluster_id);
    }

    public function test_departments(): void
    {
        $a = $this->account('Sunrise', $this->hyderabad, $this->execHyd);
        $url = "/accounts/{$a->id}/departments";

        $this->as($this->execHyd)->post($url, ['specialty' => 'UROLOGY', 'beds' => 40, 'ots' => 3, 'cases' => '~120 PCNL / URS per month'])->assertSessionHasNoErrors();
        $this->as($this->execHyd)->post($url, ['specialty' => 'UROLOGY'])->assertSessionHasErrors(['specialty' => 'This department is already on the account.']);
        $this->as($this->execHyd)->post($url, ['specialty' => 'CARDIOLOGY'])->assertSessionHasErrors('specialty');

        $dept = $a->departments()->sole();
        $this->as($this->execHyd)->put("{$url}/{$dept->id}", ['specialty' => 'UROLOGY', 'beds' => 42])->assertSessionHasNoErrors();
        $this->assertSame(42, $dept->refresh()->beds);

        $this->as($this->execHyd)->get("/accounts/{$a->id}")->assertInertia(fn (Assert $p) => $p
            ->where('account.departments.0.specialtyLabel', 'Urology')
            ->where('account.departments.0.beds', 42)
            ->where('canEdit', true));

        $this->as($this->execPune)->delete("{$url}/{$dept->id}")->assertNotFound();
        $this->as($this->execHyd)->delete("{$url}/{$dept->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, $a->departments()->count());
    }

    public function test_the_accounts_menu_entry_now_links(): void
    {
        $this->as($this->execHyd)->get('/')->assertInertia(fn (Assert $p) => $p
            ->where('nav.3.label', 'Accounts')
            ->where('nav.3.href', '/accounts'));
    }
}
