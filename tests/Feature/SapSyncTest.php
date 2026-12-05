<?php

namespace Tests\Feature;

use App\Domain\Accounts\IndianState;
use App\Models\Principal;
use App\Models\SapItem;
use App\Sap\SapCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeSapCatalog;
use Tests\TestCase;

class SapSyncTest extends TestCase
{
    use RefreshDatabase;

    private FakeSapCatalog $sap;

    protected function setUp(): void
    {
        parent::setUp();
        Principal::seedDefaults();
        // as the migration sets them for the seeded principals
        foreach (['BK' => [3, 'BK'], 'RW' => [15, 'RW'], 'DORNIER' => [5, 'DAMS']] as $code => [$firm, $prefix]) {
            Principal::where('code', $code)->update(['sap_firm_code' => $firm, 'sap_price_prefix' => $prefix]);
        }
        $this->sap = new FakeSapCatalog;
        $this->app->instance(SapCatalog::class, $this->sap);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $code, int $firm, string $group, ?float $mrp, string $updated = '2026-11-30', bool $sellable = true): array
    {
        return ['code' => $code, 'name' => "Item {$code}", 'part' => null, 'firm' => $firm, 'group' => $group, 'serial' => true, 'sellable' => $sellable, 'mrp' => $mrp, 'updated' => $updated];
    }

    public function test_items_of_the_principals_come_from_sap_with_mrp_and_msp(): void
    {
        $this->sap->items = [
            $this->item('HWPL09001', 3, 'Ultrasound - Equipt', 2800000),     // BK machine
            $this->item('HWPL09002', 3, 'Ultrasound - Spares', 12000),
            $this->item('HWPL20354', 15, 'RW-Equipment', 980000),             // RW: no MSP lists in SAP yet
            $this->item('HWPL22909', 15, 'RW-Accessories&Spares', null),      // no MRP
            $this->item('HWPL00001', 1, 'GI', 5000),                          // Olympus: not a CRM principal
        ];
        $this->sap->prices = ['HWPL09001' => [60 => 2240000.0], 'HWPL09002' => [64 => 0.0]];
        // what the CRM already holds: an MSP from the item file and a GST rate
        SapItem::create(['item_code' => 'HWPL20354', 'name' => 'old', 'principal_code' => 'RW', 'mrp' => 900000, 'msp' => 760000, 'gst_rate' => 5, 'source' => 'import']);

        $this->artisan('crm:sync-items')
            ->expectsOutputToContain('Read 4 items from SAP, saved 4; 1 with MSP from SAP price lists; 1 sellable without MRP kept inactive.')
            ->assertSuccessful();

        $bk = SapItem::find('HWPL09001');
        $this->assertSame(['BK', '2800000.00', '2240000.00', true, true, 'sap'], [$bk->principal_code, $bk->mrp, $bk->msp, $bk->is_ultrasound, $bk->active, $bk->source]);
        $this->assertFalse(SapItem::find('HWPL09002')->is_ultrasound);
        $this->assertNull(SapItem::find('HWPL09002')->msp, 'price 0 on the list: no MSP');

        $rw = SapItem::find('HWPL20354');
        $this->assertSame(['980000.00', '760000.00', 5, 'Item HWPL20354'], [$rw->mrp, $rw->msp, $rw->gst_rate, $rw->name], 'MRP from SAP; imported MSP and GST rate kept');
        $this->assertFalse(SapItem::find('HWPL22909')->active);
        $this->assertNull(SapItem::find('HWPL00001'));
        $this->assertSame(now()->toDateString(), DB::table('sap_sync_state')->where('name', 'items')->value('value'));
    }

    public function test_the_next_run_reads_only_what_changed_in_batches(): void
    {
        $this->sap->items = array_map(fn ($n) => $this->item(sprintf('HWPL%05d', $n), 15, 'RW-Equipment', 1000, '2026-10-01'), range(1, 1200));
        $this->artisan('crm:sync-items')->assertSuccessful();
        $this->assertSame(1200, SapItem::count());
        $this->assertSame(['', 'HWPL00500', 'HWPL01000'], array_column($this->sap->calls, 'after'), 'keyset pages of 500');

        $this->sap->calls = [];
        $this->artisan('crm:sync-items')->expectsOutputToContain('Read 0 items from SAP changed since')->assertSuccessful();
        $this->assertSame(now()->subDay()->toDateString(), $this->sap->calls[0]['since'], 'from the day before the last run');

        $this->sap->calls = [];
        $this->artisan('crm:sync-items', ['--full' => true])->assertSuccessful();
        $this->assertNull($this->sap->calls[0]['since']);
    }

    public function test_a_failed_sync_keeps_its_place_and_records_why(): void
    {
        DB::table('sap_sync_state')->insert(['name' => 'items', 'value' => '2026-11-01']);
        $this->sap->broken = true;
        $this->artisan('crm:sync-items')->expectsOutputToContain('Item sync failed: Login failed for user crm_read.')->assertFailed();
        $state = DB::table('sap_sync_state')->where('name', 'items')->first();
        $this->assertSame(['2026-11-01', 'Login failed for user crm_read.'], [$state->value, $state->last_error]);
    }

    public function test_nothing_runs_until_sap_is_configured(): void
    {
        $this->app->forgetInstance(SapCatalog::class);
        config(['database.connections.sap.host' => '']);
        $this->artisan('crm:sync-items')->expectsOutputToContain('not configured')->assertSuccessful();
        $this->artisan('crm:sync-sales-employees')->assertSuccessful();
        $this->artisan('sap:preflight')->assertFailed();
    }

    public function test_sales_employees(): void
    {
        $this->sap->employees = [['code' => 173, 'name' => 'Anand Rao', 'active' => true], ['code' => 12, 'name' => 'Left', 'active' => false]];
        $this->artisan('crm:sync-sales-employees')->expectsOutputToContain('Saved 2 sales employees, 1 active.')->assertSuccessful();
        $this->sap->employees[0]['name'] = 'Anand Rao K';
        $this->artisan('crm:sync-sales-employees')->assertSuccessful();
        $this->assertSame('Anand Rao K', DB::table('sap_sales_employees')->where('slp_code', 173)->value('name'));
        $this->assertSame(2, DB::table('sap_sales_employees')->count());
    }

    public function test_preflight_lists_what_is_missing_and_fails_on_what_would_be_refused(): void
    {
        config(['crm.sap_lead_series' => null]);
        $this->artisan('sap:preflight')
            ->expectsOutputToContain('The SAP consultant creates them from sap-setup/manifest.json.')
            ->expectsOutputToContain('CRM_SAP_LEAD_SERIES is not set')
            ->expectsOutputToContain('missing: RW Equipment MSP, RW Spares MSP, RW Accessories MSP, RW Consumables MSP')
            ->expectsOutputToContain('fix the FAIL rows first')
            ->assertFailed();
    }

    public function test_preflight_passes_when_sap_has_everything(): void
    {
        $manifest = json_decode(file_get_contents(base_path('sap-setup/manifest.json')), true);
        $this->sap->fields = array_map(fn ($f) => "{$f['table']}.{$f['name']}", $manifest['userFields']);
        $this->sap->tables = array_column($manifest['userTables'], 'name');
        $this->sap->codes = [
            'tax' => ['IGST0', 'IGST5', 'IGST18', 'CSGST0', 'CSGST5', 'CSGST18'],
            'warehouse' => ['STK-WH', 'DEMO-CUS', 'DEMO-HYD', 'DEMO-BAN', 'DEMO-CHE', 'DEMO-DEL', 'DEMO-KOL', 'DEMO-MUM', 'DEMO-AHM', 'DEMO-COC'],
            'partner' => ['C00963', 'C00964', 'C00965', 'C00962', 'C00966', 'C00967', 'C02505', 'C03330'],
            'state' => array_keys(IndianState::ALL),
        ];
        $this->sap->series = [3001 => ['name' => 'Leads', 'locked' => false]];
        config(['crm.sap_lead_series' => 3001]);

        // MSP lists are a warning only (decision D23): Richard Wolf has none and the check still passes
        $this->artisan('sap:preflight')
            ->expectsOutputToContain('3001 Leads')
            ->expectsOutputToContain('Ready: nothing the CRM posts is missing.')
            ->assertSuccessful();
    }

    public function test_preflight_fails_when_the_company_state_differs(): void
    {
        $this->sap->state = 'KT';
        $this->artisan('sap:preflight')->expectsOutputToContain('SAP says KT, CRM_COMPANY_STATE says TS')->assertFailed();
    }
}
