<?php

namespace App\Console\Commands;

use App\Sap\SapCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refresh the list of SAP sales employees (OSLP), hourly (docs/SPEC.md section 2.1).
 * Users are linked to one by their SAP sales employee code.
 */
class SyncSapSalesEmployees extends Command
{
    protected $signature = 'crm:sync-sales-employees';

    protected $description = 'Copy sales employees from SAP';

    public function handle(SapCatalog $sap): int
    {
        if (! $sap->configured()) {
            $this->warn('The SAP connection is not configured (SAP_DB_*): nothing to sync.');

            return self::SUCCESS;
        }
        try {
            $rows = $sap->salesEmployees();
            foreach ($rows as $r) {
                DB::table('sap_sales_employees')->updateOrInsert(['slp_code' => $r['code']], ['name' => mb_substr($r['name'], 0, 155), 'active' => $r['active'], 'updated_at' => now(), 'created_at' => now()]);
            }
            DB::table('sap_sync_state')->updateOrInsert(['name' => 'sales_employees'], ['value' => (string) count($rows), 'ran_at' => now(), 'last_error' => null]);
            $this->info('Saved '.count($rows).' sales employees, '.count(array_filter($rows, fn ($r) => $r['active'])).' active.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            DB::table('sap_sync_state')->updateOrInsert(['name' => 'sales_employees'], ['ran_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
            $this->error('Sales employee sync failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
