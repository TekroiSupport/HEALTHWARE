<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FieldNewLeadTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private Cluster $hyd;

    private Cluster $vjw;

    private Account $sunrise;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        Lookup::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $this->hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->vjw = Cluster::create(['region_id' => $south->id, 'name' => 'Vijayawada']);
        DB::table('city_cluster_map')->insert(['city' => 'vijayawada', 'cluster_id' => $this->vjw->id]);
        $this->exec = User::factory()->role(Role::Exec)->create(['name' => 'Anand']);
        $this->exec->clusters()->attach($this->hyd);
        $this->sunrise = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise Multispeciality', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id]);
    }

    private function push(array $payload, ?string $id = null, bool $keep = false, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->exec)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true])
            ->postJson('/today/sync', ['client_id' => $id ?? (string) Str::uuid(), 'kind' => 'new_lead', 'payload' => $payload, 'keep_mine' => $keep]);
    }

    /**
     * @return array<string, mixed>
     */
    private function lead(array $over = []): array
    {
        return ['contact_name' => 'Dr. Rao', 'mobile' => '98765 43210', 'specialty' => 'UROLOGY', 'hospital_name' => 'Rao Clinic', 'city' => 'Vijayawada',
            'product_interest' => 'BK_ULTRASOUND', 'source' => 'WEBSITE', 'at' => '2026-12-15T04:00:00Z', ...$over];
    }

    public function test_a_lead_made_without_signal_is_saved_when_it_syncs(): void
    {
        $this->push($this->lead())->assertOk()->assertJson(['status' => 'applied', 'message' => 'Lead saved. It is yours.']);
        $l = Lead::sole();
        $this->assertSame(['+919876543210', 'Rao Clinic', $this->vjw->id, $this->exec->id, 'ASSIGNED'], [$l->mobile, $l->hospital_name, $l->cluster_id, $l->owner_id, $l->status->value]);
        $this->assertStringContainsString('(Entered on the phone 15 Dec, 09:30)', $l->remarks);

        // one of the person's accounts: its city and cluster; a city not in the list: the person's own cluster
        $this->push($this->lead(['contact_name' => 'Dr. Iyer', 'mobile' => '9000000002', 'hospital_name' => null, 'city' => null, 'account_id' => $this->sunrise->id]))->assertJson(['status' => 'applied']);
        $iyer = Lead::where('contact_name', 'Dr. Iyer')->sole();
        $this->assertSame(['Hyderabad', $this->hyd->id, $this->sunrise->id], [$iyer->city, $iyer->cluster_id, $iyer->account_id]);
        $this->push($this->lead(['contact_name' => 'Dr. Nair', 'mobile' => '9000000003', 'hospital_name' => 'Nair Clinic', 'city' => 'Guntur']))->assertJson(['status' => 'applied']);
        $this->assertSame($this->hyd->id, Lead::where('contact_name', 'Dr. Nair')->value('cluster_id'));
    }

    public function test_a_possible_duplicate_waits_for_a_reason(): void
    {
        $this->push($this->lead())->assertJson(['status' => 'applied']);
        $id = (string) Str::uuid();
        $this->push($this->lead(['contact_name' => 'Dr. R. Rao']), $id)->assertJson([
            'status' => 'conflict', 'needsReason' => true, 'canKeepMine' => true, 'message' => 'This looks like a record already in the CRM.',
            'matches' => [['kind' => 'lead', 'name' => 'Dr. Rao']],
        ]);
        $this->assertSame(1, Lead::count());
        // the same change again without a reason: still held
        $this->push($this->lead(['contact_name' => 'Dr. R. Rao']), $id, keep: true)->assertJson(['status' => 'conflict']);
        $this->push($this->lead(['contact_name' => 'Dr. R. Rao', 'duplicate_reason' => 'His brother, same clinic']), $id, keep: true)->assertJson(['status' => 'applied']);
        $this->assertSame('His brother, same clinic', Lead::where('contact_name', 'Dr. R. Rao')->value('duplicate_reason'));

        // a hospital already among the accounts, typed as new
        $this->push($this->lead(['contact_name' => 'Dr. Das', 'mobile' => '9000000009', 'hospital_name' => 'Sunrise Multispeciality Hospital', 'city' => 'Hyderabad']))
            ->assertJson(['status' => 'conflict', 'matches' => [['kind' => 'account', 'name' => 'Sunrise Multispeciality']]]);
    }

    public function test_what_is_refused(): void
    {
        $this->push($this->lead(['mobile' => '12345']))->assertJson(['status' => 'failed', 'message' => 'Give an Indian mobile number: ten digits starting 6 to 9.']);
        $this->push($this->lead(['mobile' => null]))->assertJson(['status' => 'failed', 'message' => 'Give a mobile number or an email.']);
        $this->push($this->lead(['hospital_name' => null]))->assertJson(['status' => 'failed', 'message' => 'Choose the hospital or type its name.']);
        $other = Account::forceCreate(['company' => 'HWPL', 'name' => 'Far', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Vijayawada', 'cluster_id' => $this->vjw->id]);
        $this->push($this->lead(['account_id' => $other->id]))->assertJson(['status' => 'failed', 'message' => 'That hospital is not one of your accounts.']);
        $this->push($this->lead(['source' => 'NOPE']))->assertJson(['status' => 'failed']);
        $this->push($this->lead(), u: User::factory()->role(Role::Admin)->create())->assertForbidden();
        $nobody = User::factory()->role(Role::Exec)->create();
        $this->push($this->lead(['city' => 'Guntur', 'mobile' => '9000000004']), u: $nobody)->assertJson(['status' => 'failed', 'message' => 'The city or PIN is not in the territory list. Enter this lead on the Leads page, where the cluster can be chosen.']);
        $this->assertSame(0, Lead::count());
    }

    public function test_the_form_options_come_with_today(): void
    {
        $this->actingAs($this->exec)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true])->get('/today')
            ->assertInertia(fn (Assert $p) => $p->where('pack.options.lead.products', fn ($o) => count($o) > 0)->has('pack.options.lead.sources')->has('pack.options.lead.roles'));
    }
}
