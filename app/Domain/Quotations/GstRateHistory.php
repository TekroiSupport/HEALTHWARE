<?php

namespace App\Domain\Quotations;

/**
 * An item's GST rate, taken from the rates HWPL used for it on SAP invoices and quotations
 * (decision D24). Sales Support checks and corrects them afterwards.
 *
 * - The most used of 5% and 18% wins. 0% is used on exports and exempt sales, so it
 *   counts only for an item never sold at 5% or 18%.
 * - An item whose other rate was used on more than a fifth of its lines is listed for review.
 *
 * Pure.
 */
final class GstRateHistory
{
    /**
     * @param  iterable<array{item: string, rate: int, n: int}>  $rows  lines per item and rate
     * @return array{rates: array<string, int>, review: array<string, array<int, int>>}
     */
    public static function pick(iterable $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            if ($r['item'] === '' || ! in_array($r['rate'], GstTaxCode::RATES, true)) {
                continue;
            }
            $by[$r['item']][$r['rate']] = ($by[$r['item']][$r['rate']] ?? 0) + $r['n'];
        }

        $rates = [];
        $review = [];
        foreach ($by as $item => $counts) {
            $taxed = array_filter($counts, fn ($n, $rate) => $rate > 0, ARRAY_FILTER_USE_BOTH);
            if ($taxed === []) {
                $rates[$item] = 0;

                continue;
            }
            arsort($taxed);
            $rates[$item] = (int) array_key_first($taxed);
            $total = array_sum($taxed);
            if (count($taxed) > 1 && $total - $taxed[$rates[$item]] > $total / 5) {
                $review[$item] = $counts;
            }
        }
        ksort($rates);

        return ['rates' => $rates, 'review' => $review];
    }
}
