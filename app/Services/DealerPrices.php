<?php

namespace App\Services;

use App\Sap\SapCatalog;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A dealer's prices, from its SAP price list (docs/SPEC.md section 12) [decision D27].
 *
 * Only lists HWPL names as dealer price lists (`CRM_DEALER_PRICE_LISTS`) count. Most dealers are
 * on "GI Equipment Buying Price", HWPL's own buying price, which must never reach a dealer: a
 * dealer on any list not named has no prices until HWPL sets one.
 */
final class DealerPrices
{
    public function __construct(private readonly SapCatalog $catalog) {}

    /**
     * The dealer's price list, or null when it has none HWPL allows. Read at most hourly.
     *
     * @return array{number: int, name: string}|null
     *
     * @throws Throwable when SAP cannot be read
     */
    public function listOf(string $cardCode): ?array
    {
        $list = Cache::remember("sap.dealer_list.{$cardCode}", 3600, fn () => $this->catalog->partnerPriceList($cardCode) ?? ['number' => 0, 'name' => '']);

        return in_array($list['name'], config('crm.dealer_price_lists'), true) ? $list : null;
    }

    /**
     * The dealer's price of each item that has one.
     *
     * @param  list<string>  $items
     * @return array<string, float> item => price
     *
     * @throws Throwable when SAP cannot be read
     */
    public function prices(string $cardCode, array $items): array
    {
        $list = $this->listOf($cardCode);
        if ($list === null || $items === []) {
            return [];
        }

        return collect($this->catalog->prices(array_values(array_unique($items)), [$list['number']]))
            ->map(fn ($byList) => $byList[$list['number']] ?? null)->filter()->all();
    }
}
