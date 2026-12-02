<?php

namespace App\Console\Commands;

use App\Domain\Sap\ItemMapping;
use App\Models\Principal;
use App\Models\SapItem;
use App\Sap\SapCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refresh the CRM's copy of SAP items (docs/SPEC.md section 2.1): items of every principal
 * with a SAP manufacturer, their MRP and MSP. Runs every 15 minutes and reads only what
 * changed since the last run (from the day before, to be safe); --full reads everything.
 *
 * The CRM keeps what it owns: GST rate and product category. Item cost is never cached.
 */
class SyncSapItems extends Command
{
    protected $signature = 'crm:sync-items {--full : Read every item, not only those changed since the last run}';

    protected $description = 'Copy items, MRP and MSP from SAP';

    private const BATCH = 500;

    public function handle(SapCatalog $sap): int
    {
        if (! $sap->configured()) {
            $this->warn('The SAP connection is not configured (SAP_DB_*): nothing to sync.');

            return self::SUCCESS;
        }

        $started = now()->toDateString();
        $last = DB::table('sap_sync_state')->where('name', 'items')->value('value');
        $since = $this->option('full') || $last === null ? null : date('Y-m-d', strtotime($last.' -1 day'));

        try {
            $principals = Principal::whereNotNull('sap_firm_code')->get(['code', 'sap_firm_code', 'sap_price_prefix'])->keyBy('sap_firm_code');
            if ($principals->isEmpty()) {
                $this->warn('No principal has a SAP manufacturer set: nothing to sync.');

                return self::SUCCESS;
            }
            $lists = $sap->priceLists();
            $mrpList = $lists[(string) config('crm.sap_mrp_price_list')] ?? null;
            if ($mrpList === null) {
                throw new \RuntimeException('The MRP price list "'.config('crm.sap_mrp_price_list').'" is not in SAP.');
            }

            $read = $saved = $noMrp = $withMsp = 0;
            $after = '';
            do {
                $rows = $sap->items($principals->keys()->map(fn ($k) => (int) $k)->all(), $mrpList, $after, $since, self::BATCH);
                if ($rows === []) {
                    break;
                }
                $mspListOf = [];
                foreach ($rows as $r) {
                    $p = $principals[$r['firm']];
                    $mspListOf[$r['code']] = $p->sap_price_prefix ? ($lists[ItemMapping::mspListName($p->sap_price_prefix, $r['group'])] ?? null) : null;
                }
                $prices = $sap->prices(array_keys(array_filter($mspListOf)), array_values(array_unique(array_filter($mspListOf))));
                $current = SapItem::whereIn('item_code', array_column($rows, 'code'))->pluck('msp', 'item_code');

                foreach ($rows as $r) {
                    $msp = $mspListOf[$r['code']] === null ? null : ($prices[$r['code']][$mspListOf[$r['code']]] ?? null);
                    $row = ItemMapping::row([...$r, 'msp' => $msp], $principals[$r['firm']]->code, $current->get($r['code']) === null ? null : (float) $current->get($r['code']));
                    SapItem::updateOrCreate(['item_code' => $row['item_code']], $row);
                    $saved++;
                    $noMrp += $row['active'] || ! $r['sellable'] ? 0 : 1;
                    $withMsp += $msp !== null ? 1 : 0;
                }
                $read += count($rows);
                $after = end($rows)['code'];
            } while (count($rows) === self::BATCH);

            DB::table('sap_sync_state')->updateOrInsert(['name' => 'items'], ['value' => $started, 'ran_at' => now(), 'last_error' => null]);
            $this->info("Read {$read} items from SAP".($since ? " changed since {$since}" : '').", saved {$saved}; {$withMsp} with MSP from SAP price lists; {$noMrp} sellable without MRP kept inactive.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            DB::table('sap_sync_state')->updateOrInsert(['name' => 'items'], ['value' => $last, 'ran_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
            $this->error('Item sync failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
