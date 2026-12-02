<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use App\Services\Territory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class TerritoryAndLookupsTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'territory').'.csv';
        file_put_contents($path, $content);

        return $path;
    }

    private function importSample(): void
    {
        $file = $this->csv("\xEF\xBB\xBFregion,cluster,pin,city\nSouth,Hyderabad,500034,Hyderabad\nSouth,Hyderabad,500003,Secunderabad\nSouth,Chennai,600001,Chennai\nWest,Pune,411001,Pune\n");
        $this->artisan('crm:import-territory', ['file' => $file, '--apply' => true])->assertSuccessful();
    }

    public function test_import_checks_first_and_saves_only_with_apply(): void
    {
        $file = $this->csv("region,cluster,pin,city\nSouth,Hyderabad,500034,Hyderabad\nWest,Pune,411001,Pune\n");

        $this->artisan('crm:import-territory', ['file' => $file])
            ->expectsOutput('File is valid: 2 regions, 2 clusters, 2 PIN codes, 2 cities.')
            ->expectsOutput('Nothing saved. Run again with --apply to import.')
            ->assertSuccessful();
        $this->assertSame(0, Region::count());

        $this->artisan('crm:import-territory', ['file' => $file, '--apply' => true])
            ->expectsOutput('Added 2 regions, 2 clusters, 2 PIN codes, 2 cities.')
            ->assertSuccessful();
        $this->assertSame(['Pune', 'Hyderabad'], Cluster::orderBy('name', 'desc')->pluck('name')->all());

        // running the same file again adds nothing
        $this->artisan('crm:import-territory', ['file' => $file, '--apply' => true])
            ->expectsOutput('Added 0 regions, 0 clusters, 0 PIN codes, 0 cities.')
            ->assertSuccessful();
    }

    public function test_a_file_with_any_bad_row_imports_nothing(): void
    {
        $file = $this->csv("region,cluster,pin,city\nSouth,Hyderabad,500034,\nSouth,Chennai,12345,\n");

        $this->artisan('crm:import-territory', ['file' => $file, '--apply' => true])
            ->expectsOutput('1 row(s) need fixing. Nothing was imported.')
            ->expectsOutput('  Line 3: "12345" is not a six-digit PIN code.')
            ->assertFailed();
        $this->assertSame(0, Region::count());
    }

    public function test_a_later_file_can_move_a_pin_and_says_so(): void
    {
        $this->importSample();
        $file = $this->csv("region,cluster,pin,city\nSouth,Secunderabad,500003,\n");

        $this->artisan('crm:import-territory', ['file' => $file, '--apply' => true])
            ->expectsOutput('1 existing mapping(s) moved:')
            ->expectsOutput('  PIN 500003: Hyderabad → Secunderabad')
            ->assertSuccessful();
    }

    public function test_resolver_reads_the_saved_mapping(): void
    {
        $this->importSample();
        $resolver = app(Territory::class)->resolver();
        $hyderabad = Cluster::where('name', 'Hyderabad')->value('id');
        $pune = Cluster::where('name', 'Pune')->value('id');

        $this->assertSame(['cluster' => $hyderabad, 'matchedOn' => 'pin'], $resolver->resolve('500003', null));
        $this->assertSame(['cluster' => $pune, 'matchedOn' => 'city'], $resolver->resolve('999999', 'PUNE'));
        $this->assertNull($resolver->resolve('110001', 'Delhi')['cluster']);
    }

    public function test_rm_covers_regions_and_sees_all_their_clusters(): void
    {
        $this->importSample();
        $rm = User::factory()->role(Role::Rm)->create();

        $this->artisan('crm:assign-territory', ['email' => $rm->email, '--region' => ['South']])
            ->assertSuccessful();

        $south = Cluster::whereIn('name', ['Hyderabad', 'Chennai'])->pluck('id')->sort()->values()->all();
        $this->assertSame($south, $rm->territoryClusterIds());

        $this->artisan('crm:assign-territory', ['email' => $rm->email, '--cluster' => ['Pune']])
            ->expectsOutput('A Regional Manager covers regions: use --region, not --cluster.')
            ->assertFailed();
    }

    public function test_exec_covers_clusters(): void
    {
        $this->importSample();
        $exec = User::factory()->role(Role::Exec)->create();

        $this->artisan('crm:assign-territory', ['email' => $exec->email, '--cluster' => ['Hyderabad', 'Pune']])
            ->assertSuccessful();
        $this->assertSame(Cluster::whereIn('name', ['Hyderabad', 'Pune'])->pluck('id')->sort()->values()->all(), $exec->territoryClusterIds());

        $this->artisan('crm:assign-territory', ['email' => $exec->email, '--cluster' => ['Atlantis']])
            ->expectsOutput('Unknown cluster: Atlantis.')
            ->assertFailed();
        $this->assertCount(2, $exec->territoryClusterIds(), 'a failed change leaves the old territory');
    }

    public function test_national_roles_see_every_cluster_and_dealers_none(): void
    {
        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->assertNull($nsm->territoryClusterIds());
        $this->artisan('crm:assign-territory', ['email' => $nsm->email, '--region' => ['South']])
            ->expectsOutput('National Sales Manager sees every region; no territory to set.')
            ->assertFailed();

        $this->assertSame([], User::factory()->role(Role::Dealer)->create()->territoryClusterIds());
    }

    public function test_lookup_seeding_adds_spec_values_and_never_overwrites(): void
    {
        $this->artisan('crm:seed-lookups')->expectsOutputToContain('Added')->assertSuccessful();

        $this->assertSame(
            ['Individual', 'Corporate', 'Government', 'Trust', 'Medical College'],
            array_column(Lookup::options(LookupList::AccountClassification), 'label'),
        );

        // Admin renames one value and switches another off
        Lookup::where(['list' => 'loss_reason', 'code' => 'PRICING'])->update(['label' => 'Price too high']);
        Lookup::where(['list' => 'loss_reason', 'code' => 'UNAVAILABLE'])->update(['active' => false]);

        $this->artisan('crm:seed-lookups')->expectsOutput('All dropdown values are already present.')->assertSuccessful();

        $labels = array_column(Lookup::options(LookupList::LossReason), 'label', 'code');
        $this->assertSame('Price too high', $labels['PRICING']);
        $this->assertArrayNotHasKey('UNAVAILABLE', $labels);
    }

    public function test_lookup_rule_accepts_only_active_codes(): void
    {
        Lookup::seedDefaults();
        Lookup::where(['list' => 'loss_reason', 'code' => 'UNAVAILABLE'])->update(['active' => false]);
        $rule = ['reason' => [Lookup::rule(LookupList::LossReason)]];

        $this->assertTrue(Validator::make(['reason' => 'BUDGET'], $rule)->passes());
        $this->assertFalse(Validator::make(['reason' => 'UNAVAILABLE'], $rule)->passes());
        $this->assertFalse(Validator::make(['reason' => 'Budget Constraint'], $rule)->passes(), 'labels are not codes');
    }
}
