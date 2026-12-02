<?php

namespace Tests\Feature;

use App\Models\Principal;
use App\Models\SapItem;
use App\Sap\SapGstHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GstRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Principal::seedDefaults();
    }

    public function test_the_item_import_takes_an_optional_gst_rate(): void
    {
        $this->artisan('crm:import-items', ['file' => base_path('database/sample/items.csv'), '--apply' => true])->assertSuccessful();
        $this->assertSame(5, SapItem::find('RW-4K')->gst_rate);
        $this->assertSame(18, SapItem::find('RW-LS')->gst_rate);

        $file = tempnam(sys_get_temp_dir(), 'it');
        file_put_contents($file, "item_code,name,part_number,principal,product,mrp,msp,cost,ultrasound,gst_rate\nRW-4K,Head,,RW,,100000,,,no,12\n");
        $this->artisan('crm:import-items', ['file' => $file, '--apply' => true])->expectsOutputToContain('Line 2: GST rate must be 0, 5 or 18.')->assertFailed();

        // a file without the column keeps the rates already set
        file_put_contents($file, "item_code,name,part_number,principal,product,mrp,msp,cost,ultrasound\nRW-4K,Head,,RW,,110000,,,no\n");
        $this->artisan('crm:import-items', ['file' => $file, '--apply' => true])->assertSuccessful();
        $this->assertSame(5, SapItem::find('RW-4K')->gst_rate);
        unlink($file);
    }

    public function test_missing_rates_are_filled_from_sap_history_and_set_ones_kept(): void
    {
        foreach (['HWPL20354' => null, 'HWPL22909' => null, 'HWPL00001' => null, 'KEPT' => 5] as $code => $rate) {
            SapItem::create(['item_code' => $code, 'name' => $code, 'principal_code' => 'RW', 'mrp' => 1000, 'gst_rate' => $rate]);
        }
        $this->app->instance(SapGstHistory::class, new class extends SapGstHistory
        {
            public function since(string $date): array
            {
                return [
                    ['item' => 'HWPL20354', 'rate' => 5, 'n' => 40], ['item' => 'HWPL20354', 'rate' => 18, 'n' => 30],
                    ['item' => 'HWPL22909', 'rate' => 18, 'n' => 12],
                    ['item' => 'KEPT', 'rate' => 18, 'n' => 99],
                ];
            }
        });

        $this->artisan('crm:seed-gst-rates')
            ->expectsOutputToContain('2 of 3 items without a GST rate can be filled from SAP.')
            ->expectsOutputToContain('HWPL20354: 5% × 40, 18% × 30 → 5%')
            ->expectsOutputToContain('1 items have no GST history in SAP')
            ->expectsOutputToContain('Nothing saved.')
            ->assertSuccessful();
        $this->assertNull(SapItem::find('HWPL20354')->gst_rate);

        $this->artisan('crm:seed-gst-rates', ['--apply' => true])->assertSuccessful();
        $this->assertSame([5, 18, null, 5], array_map(fn ($c) => SapItem::find($c)->gst_rate, ['HWPL20354', 'HWPL22909', 'HWPL00001', 'KEPT']));

        $this->artisan('crm:seed-gst-rates', ['--since' => 'last year'])->assertFailed();
    }
}
