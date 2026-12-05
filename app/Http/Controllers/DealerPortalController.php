<?php

namespace App\Http\Controllers;

use App\Domain\Accounts\Ageing;
use App\Domain\Dealers\DealerOrderRules;
use App\Models\DealerOrder;
use App\Models\EndUserPo;
use App\Models\SapItem;
use App\Models\SapPartner;
use App\Sap\SapAccountFinancials;
use App\Services\DealerPrices;
use App\Support\Like;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The dealer portal's own screens: home and price list (docs/SPEC.md section 12). A dealer
 * sees only its own business partner; MSP, cost and HWPL's buying prices never reach it.
 */
class DealerPortalController extends Controller
{
    public function home(Request $request, SapAccountFinancials $financials, DealerPrices $prices): Response
    {
        $user = $request->user();
        $code = (string) $user->dealer_card_code;
        $dealer = SapPartner::find($code);
        $orders = DealerOrder::query()->visibleTo($user)->with('job')->latest('id')->limit(200)->get();
        $count = fn (string $status) => $orders->filter(fn (DealerOrder $o) => $o->shownStatus() === $status)->count();

        $account = null;
        $sapError = null;
        try {
            $invoices = $financials->openInvoices($code);
            $account = [
                'ageing' => Ageing::summary($invoices, now()->toDateString()),
                'invoices' => array_map(fn ($i) => [...$i, 'daysOverdue' => Ageing::daysOverdue($i['due'], now()->toDateString())], array_slice($invoices, 0, 10)),
            ];
            $list = $prices->listOf($code);
        } catch (Throwable) {
            $sapError = 'SAP could not be read just now: your account is not shown.';
            $list = null;
        }

        return Inertia::render('Dealer/Home', [
            'dealer' => ['name' => $dealer?->name ?? $code, 'city' => $dealer?->city],
            'counts' => [
                ['label' => 'Waiting for approval', 'value' => $count(DealerOrderRules::PENDING)],
                ['label' => 'Returned to you', 'value' => $count(DealerOrderRules::RETURNED)],
                ['label' => 'On credit hold', 'value' => $count(DealerOrderRules::CREDIT_HOLD)],
                ['label' => 'Ordered', 'value' => $count(DealerOrderRules::ORDERED)],
            ],
            'recent' => $orders->take(6)->map(fn (DealerOrder $o) => [
                'id' => $o->id, 'ref' => $o->reference(), 'poNumber' => $o->po_number, 'total' => (float) $o->total, 'at' => $o->created_at->format('d M Y'),
                'status' => DealerOrderRules::label($o->shownStatus()),
                'orderNumber' => $o->orderNumber(),
            ])->values(),
            'endUserPos' => EndUserPo::query()->visibleTo($user)->count(),
            'account' => $account,
            'priceList' => $list['name'] ?? null,
            'sapError' => $sapError,
        ]);
    }

    public function prices(Request $request, DealerPrices $prices): Response
    {
        $user = $request->user();
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);
        $items = SapItem::where('company', $user->company)->where('active', true)
            ->when($q !== '', fn ($b) => $b->where(fn ($b) => $b->where('name', 'like', Like::contains($q))->orWhere('item_code', 'like', Like::contains($q))->orWhere('part_number', 'like', Like::contains($q))))
            ->orderBy('principal_code')->orderBy('name')->limit(50)->get(['item_code', 'name', 'part_number', 'principal_code', 'mrp']);

        $sapError = null;
        $list = null;
        $dealerPrices = [];
        try {
            $list = $prices->listOf((string) $user->dealer_card_code);
            $dealerPrices = $prices->prices((string) $user->dealer_card_code, $items->pluck('item_code')->all());
        } catch (Throwable) {
            $sapError = 'SAP could not be read just now: your prices are not shown.';
        }

        return Inertia::render('Dealer/Prices', [
            'q' => $q,
            'priceList' => $list['name'] ?? null,
            'sapError' => $sapError,
            'items' => $items->map(fn (SapItem $i) => [
                'itemCode' => $i->item_code, 'name' => $i->name, 'partNumber' => $i->part_number, 'principal' => $i->principal_code,
                'mrp' => (float) $i->mrp, 'price' => $dealerPrices[$i->item_code] ?? null,
            ])->values(),
        ]);
    }
}
