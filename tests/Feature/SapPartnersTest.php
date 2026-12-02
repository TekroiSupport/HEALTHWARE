<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\QueueItem;
use App\Models\Region;
use App\Models\SapPartner;
use App\Models\User;
use App\Sap\SapAccountFinancials;
use App\Sap\SapCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Fakes\FakeSapCatalog;
use Tests\TestCase;

class SapPartnersTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $support;

    private Cluster $hyd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 10:00:00');
        Lookup::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $this->hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->exec = User::factory()->role(Role::Exec)->create();
        $this->exec->clusters()->attach($this->hyd);
        $this->support = User::factory()->role(Role::Support)->create(['name' => 'Kavya Shah']);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function partner(array $over = []): SapPartner
    {
        return SapPartner::create(array_merge([
            'card_code' => 'C00320', 'name' => 'Lotus Hospitals Pvt Ltd', 'card_type' => 'C', 'gstin' => '36AABCL1234B1ZB',
            'city' => 'Hyderabad', 'state' => 'TS', 'phone1' => '040 2345 6789',
        ], $over));
    }

    private function account(array $over = []): Account
    {
        return Account::forceCreate(array_merge(['company' => 'HWPL', 'name' => 'Lotus Hospital', 'classification' => 'CORPORATE', 'address' => 'x',
            'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id, 'owner_id' => $this->exec->id], $over));
    }

    public function test_customers_and_leads_are_copied_from_sap(): void
    {
        $sap = new FakeSapCatalog;
        $sap->partners = [
            ['card_code' => 'C00320', 'name' => 'Lotus', 'card_type' => 'C', 'gstin' => '36AABCL1234B1ZB', 'phone1' => null, 'phone2' => null, 'cellular' => null, 'email' => null,
                'city' => 'Hyderabad', 'state' => 'TS', 'zip' => '500034', 'slp_code' => 173, 'group_code' => 103, 'frozen' => false, 'sap_updated_on' => '2026-11-30'],
            ['card_code' => 'L13580', 'name' => 'ILS Hospital - Raipur', 'card_type' => 'L', 'gstin' => '22AABCJ2967K1ZH', 'phone1' => null, 'phone2' => null, 'cellular' => null, 'email' => null,
                'city' => 'Tikrapara', 'state' => 'CT', 'zip' => null, 'slp_code' => null, 'group_code' => 107, 'frozen' => false, 'sap_updated_on' => '2026-11-24'],
        ];
        $this->app->instance(SapCatalog::class, $sap);

        $this->artisan('crm:sync-partners')->expectsOutputToContain('Saved 2 customers and leads from SAP.')->assertSuccessful();
        $this->assertSame(['Customer', 'Lead'], SapPartner::orderBy('card_code')->get()->map->typeLabel()->all());

        $sap->partners[0]['name'] = 'Lotus Hospitals';
        $sap->partners[0]['sap_updated_on'] = '2026-12-02';   // changed in SAP today
        $this->artisan('crm:sync-partners')->expectsOutputToContain('changed since 2026-12-01')->assertSuccessful();
        $this->assertSame('Lotus Hospitals', SapPartner::find('C00320')->name);
    }

    public function test_creating_an_account_finds_it_in_sap_first(): void
    {
        $this->partner();
        $valid = ['name' => 'Lotus Hospital', 'classification' => 'CORPORATE', 'address' => '12 Road No. 1', 'city' => 'Hyderabad', 'state' => 'TS',
            'pin' => '500034', 'gstin' => '36AABCL1234B1ZB', 'cluster_id' => $this->hyd->id];

        $this->as($this->exec)->post('/accounts', $valid)->assertSessionHas('duplicates', fn ($d) => $d[0]['id'] === 'sap:C00320'
            && $d[0]['sap'] === 'C00320 · Customer in SAP' && in_array('Same GSTIN', $d[0]['reasons'], true));
        $this->assertSame(0, Account::count());

        $this->as($this->exec)->post('/accounts', [...$valid, 'duplicate_reason' => 'Sales Support will link it'])->assertSessionHasNoErrors();
        $this->assertNull(Account::sole()->sap_card_code, 'never set from the create screen');

        // once linked, the SAP customer no longer shows as a possible duplicate
        Account::sole()->forceFill(['sap_card_code' => 'C00320'])->save();
        $this->as($this->exec)->post('/accounts', [...$valid, 'name' => 'Lotus Hospital Annexe', 'gstin' => null])->assertSessionHas('duplicates', fn ($d) => collect($d)->every(fn ($x) => ! str_starts_with((string) $x['id'], 'sap:')));
    }

    public function test_sales_support_links_an_account_to_its_sap_customer(): void
    {
        $this->partner();
        $a = $this->account();

        $this->as($this->exec)->get("/accounts/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('sap.canLink', false)->where('sap.candidates', []));
        $this->as($this->support)->get("/accounts/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('sap.canLink', true)
            ->where('sap.candidates.0.code', 'C00320')->where('sap.candidates.0.reasons', ['Same name in the same city']));

        $this->as($this->exec)->post("/accounts/{$a->id}/sap-link", ['card_code' => 'C00320'])->assertForbidden();
        $this->as($this->support)->post("/accounts/{$a->id}/sap-link", ['card_code' => 'C99999'])->assertSessionHasErrors(['card_code' => 'That customer is not in SAP (or not copied yet).']);
        $this->as($this->support)->post("/accounts/{$a->id}/sap-link", ['card_code' => 'C00320'])->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertSame(['C00320', 'TS', '36AABCL1234B1ZB', $this->support->id], [$a->sap_card_code, $a->state, $a->gstin, $a->sap_linked_by], 'state and GSTIN filled from SAP');
        $this->as($this->exec)->get("/accounts/{$a->id}")->assertInertia(fn (Assert $p) => $p->where('sap.code', 'C00320')->where('sap.linkedBy', 'Kavya Shah'));

        $this->as($this->support)->post("/accounts/{$a->id}/sap-link", ['card_code' => 'C00320'])->assertSessionHasErrors(['card_code' => 'This account is already linked to C00320.']);
        $b = $this->account(['name' => 'Lotus Annexe']);
        $this->as($this->support)->post("/accounts/{$b->id}/sap-link", ['card_code' => 'C00320'])->assertSessionHasErrors(['card_code' => 'C00320 is already the SAP customer of Lotus Hospital.']);
    }

    public function test_no_link_while_the_crm_is_creating_the_customer_in_sap(): void
    {
        $this->partner();
        $a = $this->account();
        QueueItem::create(['uuid' => 'u1', 'doc_type' => 'business_partner', 'operation' => 'create', 'record_type' => 'account', 'record_id' => $a->id, 'record_version' => 1, 'payload' => [], 'status' => 'pending']);
        $this->as($this->support)->post("/accounts/{$a->id}/sap-link", ['card_code' => 'C00320'])->assertSessionHasErrors('card_code');
    }

    public function test_financials_are_read_live_only_when_asked(): void
    {
        $a = $this->account(['sap_card_code' => 'C00087']);
        $fake = new class extends SapAccountFinancials
        {
            public int $reads = 0;

            public bool $broken = false;

            public function for(string $cardCode, string $itemsSince): array
            {
                $this->reads++;
                if ($this->broken) {
                    throw new RuntimeException('timeout');
                }

                return [
                    'openInvoices' => [['docNum' => 240562, 'date' => '2026-07-01', 'due' => '2026-08-01', 'ref' => 'PO-77', 'total' => 324000.0, 'balance' => 124000.0],
                        ['docNum' => 240990, 'date' => '2026-11-20', 'due' => '2026-12-20', 'ref' => null, 'total' => 50000.0, 'balance' => 50000.0]],
                    'credits' => 0.0, 'openOrders' => [], 'invoices' => [], 'years' => [['year' => '2026–27', 'total' => 374000.0, 'count' => 2]], 'topItems' => [],
                ];
            }
        };
        $this->app->instance(SapAccountFinancials::class, $fake);

        $this->as($this->exec)->get("/accounts/{$a->id}")->assertInertia(fn (Assert $p) => $p->missing('financials'));
        $this->assertSame(0, $fake->reads, 'not read when the page opens');

        $this->as($this->exec)->get("/accounts/{$a->id}", ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Accounts/Show', 'X-Inertia-Partial-Data' => 'financials', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
            ->assertOk()->assertJsonPath('props.financials.ageing.total', 174000)
            ->assertJsonPath('props.financials.ageing.buckets.Over 90 days', 124000)
            ->assertJsonPath('props.financials.openInvoices.0.daysOverdue', 123);
        $this->assertSame(1, $fake->reads);

        $fake->broken = true;
        $this->as($this->exec)->get("/accounts/{$a->id}", ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Accounts/Show', 'X-Inertia-Partial-Data' => 'financials', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
            ->assertJsonPath('props.financials.error', 'SAP could not be read just now. Try again in a minute.');
    }
}
