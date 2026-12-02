<?php

namespace App\Console\Commands;

use App\Domain\Quotations\GstRateHistory;
use App\Models\SapItem;
use App\Sap\SapGstHistory;
use Illuminate\Console\Command;

/**
 * Fill the GST rate of items that have none, from what HWPL used in SAP (decision D24).
 * Rates already set, by import or by Sales Support, are never changed.
 */
class SeedGstRates extends Command
{
    protected $signature = 'crm:seed-gst-rates {--since=2024-04-01 : Count SAP lines from this date} {--apply : Save (without it, nothing is saved)}';

    protected $description = 'Fill missing item GST rates from SAP invoices and quotations';

    public function handle(SapGstHistory $history): int
    {
        $since = (string) $this->option('since');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
            $this->error('--since must be a date like 2024-04-01.');

            return self::FAILURE;
        }

        $picked = GstRateHistory::pick($history->since($since));
        $missing = SapItem::whereNull('gst_rate')->pluck('item_code')->all();
        $fill = array_intersect_key($picked['rates'], array_flip($missing));

        $this->info(count($fill).' of '.count($missing).' items without a GST rate can be filled from SAP.');
        $review = array_intersect_key($picked['review'], $fill);
        if ($review !== []) {
            $this->warn(count($review).' of them were sold at more than one rate. Sales Support should check:');
            foreach (array_slice($review, 0, 50, true) as $item => $counts) {
                $this->line("  {$item}: ".implode(', ', array_map(fn ($rate, $n) => "{$rate}% × {$n}", array_keys($counts), $counts))." → {$fill[$item]}%");
            }
        }
        $left = count($missing) - count($fill);
        if ($left > 0) {
            $this->line("{$left} items have no GST history in SAP: set their rate by import.");
        }

        if (! $this->option('apply')) {
            $this->line('Nothing saved. Run again with --apply to save.');

            return self::SUCCESS;
        }
        foreach ($fill as $item => $rate) {
            SapItem::whereKey($item)->whereNull('gst_rate')->update(['gst_rate' => $rate]);
        }
        $this->info('Saved '.count($fill).' GST rates.');

        return self::SUCCESS;
    }
}
