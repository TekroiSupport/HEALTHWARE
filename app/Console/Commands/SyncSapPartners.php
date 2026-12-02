<?php

namespace App\Console\Commands;

use App\Models\SapPartner;
use App\Sap\SapCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refresh the CRM's copy of SAP customers and leads (docs/SPEC.md section 2.1), every
 * 5 minutes, reading only what changed since the last run; --full reads everything.
 * Used by "search before create" and by linking an account to its SAP customer.
 */
class SyncSapPartners extends Command
{
    protected $signature = 'crm:sync-partners {--full : Read every customer and lead, not only those changed}';

    protected $description = 'Copy customers and leads from SAP';

    private const BATCH = 1000;

    public function handle(SapCatalog $sap): int
    {
        if (! $sap->configured()) {
            $this->warn('The SAP connection is not configured (SAP_DB_*): nothing to sync.');

            return self::SUCCESS;
        }

        $started = now()->toDateString();
        $last = DB::table('sap_sync_state')->where('name', 'partners')->value('value');
        $since = $this->option('full') || $last === null ? null : date('Y-m-d', strtotime($last.' -1 day'));

        try {
            $read = 0;
            $after = '';
            do {
                $rows = $sap->partners($after, $since, self::BATCH);
                foreach ($rows as $r) {
                    SapPartner::updateOrCreate(['card_code' => $r['card_code']], $r);
                }
                $read += count($rows);
                $after = $rows === [] ? $after : end($rows)['card_code'];
            } while (count($rows) === self::BATCH);

            DB::table('sap_sync_state')->updateOrInsert(['name' => 'partners'], ['value' => $started, 'ran_at' => now(), 'last_error' => null]);
            $this->info("Saved {$read} customers and leads from SAP".($since ? " changed since {$since}" : '').'.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            DB::table('sap_sync_state')->updateOrInsert(['name' => 'partners'], ['value' => $last, 'ran_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
            $this->error('Customer sync failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
