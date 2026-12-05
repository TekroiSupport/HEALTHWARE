<?php

namespace App\Services;

use App\Domain\Dealers\DealerOrderRules;
use App\Domain\Dealers\SerialRules;
use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Models\Account;
use App\Models\DealerOrder;
use App\Models\DealerOrderLine;
use App\Models\DealerOrderLink;
use App\Models\EndUserPo;
use App\Models\EndUserPoLine;
use App\Models\Installation;
use App\Models\OrderRequest;
use App\Models\QueueItem;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Models\SerialAllocation;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\Payloads\EquipmentCardInstallPayload;
use App\Sap\SapSerials;
use App\Support\Like;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Delivered serials, their end users, installations and the trace search (docs/SPEC.md section 12).
 *
 * Serials are read live from SAP for orders whose sales order has posted; what the CRM adds
 * (allocation to an end user, installation report) is kept by the SAP equipment card number.
 */
final class Serials
{
    public const SAP_DOWN = 'SAP could not be read just now: serials are not shown.';

    public function __construct(
        private readonly SapSerials $sap,
        private readonly CrmQueue $queue,
    ) {}

    /**
     * The units delivered on an order, with what the CRM knows of each. Empty until its sales order posts.
     *
     * @return list<array<string, mixed>>
     *
     * @throws Throwable when SAP cannot be read
     */
    public function forOrder(DealerOrder|OrderRequest $order): array
    {
        $entry = $this->orderEntry($order);

        return $entry === null ? [] : $this->describe($this->sap->forOrders([$entry]));
    }

    /**
     * Give a delivered serial of a dealer order to one of the end-user PO lines that order serves.
     */
    public function allocate(User $by, DealerOrder $o, int $card, int $poLineId): void
    {
        $unit = $this->unitOf($o, $card, 'end_user_po_line_id');
        $poLine = EndUserPoLine::with('po')->find($poLineId);
        if ($poLine === null || ! EndUserPo::query()->visibleTo($by)->whereKey($poLine->end_user_po_id)->exists()) {
            throw ValidationException::withMessages(['end_user_po_line_id' => 'Choose an end-user PO.']);
        }

        DB::transaction(function () use ($by, $o, $unit, $poLine) {
            $linked = (float) DealerOrderLink::where('end_user_po_line_id', $poLine->id)
                ->whereIn('dealer_order_line_id', $o->lines()->where('item_code', $unit['item'])->select('id'))->lockForUpdate()->sum('quantity');
            $allocated = (float) SerialAllocation::where(['dealer_order_id' => $o->id, 'end_user_po_line_id' => $poLine->id])->lockForUpdate()->count();
            $problem = SerialRules::allocationProblem($unit['item'], $poLine->item_code, $linked, $allocated, SerialAllocation::where('sap_card', $unit['card'])->exists());
            if ($problem !== null) {
                throw ValidationException::withMessages(['end_user_po_line_id' => $problem]);
            }
            SerialAllocation::create(['sap_card' => $unit['card'], 'serial' => $unit['serial'], 'item_code' => $unit['item'],
                'dealer_order_id' => $o->id, 'end_user_po_line_id' => $poLine->id, 'allocated_by' => $by->id]);
        });
    }

    public function unallocate(SerialAllocation $a): void
    {
        if (Installation::where('sap_card', $a->sap_card)->exists()) {
            throw ValidationException::withMessages(['end_user_po_line_id' => 'The unit is installed: its end user stays.']);
        }
        $a->delete();
    }

    /**
     * Record the installation with its report; the queue updates the unit's equipment card in SAP.
     */
    public function install(User $by, DealerOrder|OrderRequest $order, int $card, string $installedOn, string $location, UploadedFile $report): Installation
    {
        $unit = $this->unitOf($order, $card, 'installed_on');
        $allocation = SerialAllocation::with('poLine.po.account')->where('sap_card', $card)->first();
        if ($order instanceof DealerOrder && $allocation === null) {
            throw ValidationException::withMessages(['installed_on' => 'Give the serial to its end user first.']);
        }
        $problem = SerialRules::installationProblem($unit['delivered'], $installedOn, now()->toDateString(),
            $unit['installed'] || Installation::where('sap_card', $card)->exists());
        if ($problem !== null) {
            throw ValidationException::withMessages(['installed_on' => $problem]);
        }

        return DB::transaction(function () use ($by, $order, $unit, $installedOn, $location, $report, $allocation) {
            $i = Installation::create([
                'sap_card' => $unit['card'],
                'serial' => $unit['serial'],
                'item_code' => $unit['item'],
                'dealer_order_id' => $order instanceof DealerOrder ? $order->id : null,
                'order_request_id' => $order instanceof OrderRequest ? $order->id : null,
                'installed_on' => $installedOn,
                'location' => $location,
                'report_file' => $report->store('installations', 'local'),
                'report_file_name' => mb_substr($report->getClientOriginalName(), 0, 150),
                'created_by' => $by->id,
            ]);
            $job = $this->queue->add(DocumentType::EquipmentCard, 'update', 'installation', $i->id, 1,
                EquipmentCardInstallPayload::from($i, $allocation?->poLine->po->account?->sap_card_code),
                $by->id, null, "CustomerEquipmentCards({$unit['card']})");
            $i->update(['queue_item_id' => $job->id]);

            return $i;
        });
    }

    /**
     * Trace search (section 12): by dealer, end user, dealer PO, end-user PO, order, item or part
     * number, serial or installation report, the chain Opportunity → Quotation → Dealer PO →
     * End-user PO → Order → Delivery → Serial → Installation, with both prices.
     *
     * @return array{chains: list<array<string, mixed>>, sapError: string|null}
     */
    public function trace(User $user, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['chains' => [], 'sapError' => null];
        }
        $like = Like::contains($q);
        $number = ctype_digit($q) ? (int) $q : null;
        $refId = preg_match('/^(DO|EUPO|IR)-?0*(\d+)$/i', $q, $m) ? [strtoupper($m[1]), (int) $m[2]] : null;
        $sapError = null;

        // serials in SAP, and the sales orders they came on
        $sapUnits = [];
        if (mb_strlen($q) >= 3) {
            try {
                $sapUnits = $this->sap->search($q);
            } catch (Throwable) {
                $sapError = self::SAP_DOWN;
            }
        }
        $soEntries = array_values(array_unique(array_filter(array_column($sapUnits, 'order'))));
        $installCards = Installation::where('serial', 'like', $like)
            ->when($refId !== null && $refId[0] === 'IR', fn ($b) => $b->orWhere('id', $refId[1]))->limit(50)->get(['sap_card', 'dealer_order_id', 'order_request_id']);
        $allocCards = SerialAllocation::where('serial', 'like', $like)->limit(50)->pluck('dealer_order_id');
        $jobIds = fn () => QueueItem::where('doc_type', DocumentType::SalesOrder->value)
            ->where(fn ($b) => $b->when($number !== null, fn ($b) => $b->orWhere('sap_docnum', $number))->when($soEntries !== [], fn ($b) => $b->orWhereIn('sap_key', array_map('strval', $soEntries))))
            ->when($number === null && $soEntries === [], fn ($b) => $b->whereRaw('1 = 0'))->select('id');

        $dealerOrders = DealerOrder::query()->visibleTo($user)->where(fn ($b) => $b
            ->where('dealer_name', 'like', $like)->orWhere('po_number', 'like', $like)
            ->orWhereIn('id', DealerOrderLine::where('item_code', 'like', $like)->orWhere('name', 'like', $like)->orWhere('part_number', 'like', $like)->select('dealer_order_id'))
            ->orWhereIn('id', DealerOrderLine::whereIn('id', DealerOrderLink::whereIn('end_user_po_line_id',
                EndUserPoLine::whereIn('end_user_po_id', EndUserPo::where('po_number', 'like', $like)->orWhere('organisation', 'like', $like)->orWhere('end_user', 'like', $like)
                    ->when($refId !== null && $refId[0] === 'EUPO', fn ($b) => $b->orWhere('id', $refId[1]))->select('id'))->select('id'))->select('dealer_order_line_id'))->select('dealer_order_id'))
            ->orWhereIn('id', $installCards->pluck('dealer_order_id')->filter()->merge($allocCards)->all())
            ->orWhereIn('queue_item_id', $jobIds())
            ->when($refId !== null && $refId[0] === 'DO', fn ($b) => $b->orWhere('id', $refId[1])))
            ->with(['lines.links.poLine.po', 'opportunity:id,title', 'job'])->latest('id')->limit(10)->get();

        $directOrders = OrderRequest::query()->visibleTo($user)->where(fn ($b) => $b
            ->where('po_number', 'like', $like)
            ->orWhereIn('account_id', Account::where('name', 'like', $like)->select('id'))
            ->orWhereIn('quote_version_id', QuoteLine::where('item_code', 'like', $like)->orWhere('name', 'like', $like)->orWhere('part_number', 'like', $like)->select('quote_version_id'))
            ->orWhereIn('id', $installCards->pluck('order_request_id')->filter()->all())
            ->orWhereIn('queue_item_id', $jobIds()))
            ->with(['proforma.lines', 'opportunity:id,title', 'account:id,name', 'job'])->latest('id')->limit(10)->get();

        // every unit of the matched orders, in one read
        $orders = $dealerOrders->concat($directOrders);
        $entries = $orders->map(fn ($o) => $this->orderEntry($o))->filter()->values()->all();
        $units = [];
        if ($entries !== [] && $sapError === null) {
            try {
                $units = $this->describe($this->sap->forOrders($entries));
            } catch (Throwable) {
                $sapError = self::SAP_DOWN;
            }
        }
        $unitsByOrder = collect($units)->groupBy('order');

        // a dealer does not see Healthware's opportunity or quotation behind its order
        $internal = $user->role !== Role::Dealer;
        $chains = $dealerOrders->map(fn (DealerOrder $o) => $this->dealerChain($o, $unitsByOrder->get($this->orderEntry($o) ?? -1, collect()), $internal))
            ->concat($directOrders->map(fn (OrderRequest $r) => $this->directChain($r, $unitsByOrder->get($this->orderEntry($r) ?? -1, collect()))))
            ->values()->all();

        // a serial that is in SAP but came on no CRM order: shown to national roles
        $known = collect($units)->pluck('card');
        $orphans = collect($sapUnits)->reject(fn ($u) => $known->contains($u['card']))->values();
        if ($orphans->isNotEmpty() && $user->dataScope()->isEverything()) {
            $chains[] = ['kind' => 'sap', 'title' => 'In SAP, not from a CRM order', 'units' => $this->describe($orphans->all())];
        }

        return ['chains' => $chains, 'sapError' => $sapError];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $units
     * @return array<string, mixed>
     */
    private function dealerChain(DealerOrder $o, Collection $units, bool $internal): array
    {
        $pos = $o->lines->flatMap(fn ($l) => $l->links->map(fn ($k) => $k->poLine->po))->unique('id')->values();
        $pi = $o->opportunity && $internal ? QuoteVersion::where('opportunity_id', $o->opportunity_id)->where('category', 'PI')->latest('version')->first() : null;
        $prices = $o->lines->keyBy('item_code');

        return [
            'kind' => 'dealer',
            'title' => "Dealer order {$o->reference()} · {$o->dealer_name}",
            'link' => "/dealer-orders/{$o->id}",
            'opportunity' => $o->opportunity && $internal ? ['id' => $o->opportunity->id, 'title' => $o->opportunity->title] : null,
            'quotation' => $pi ? ['id' => $pi->id, 'label' => "{$pi->quote_no} v{$pi->version}"] : null,
            'dealerPo' => $o->po_number,
            'endUserPos' => $pos->map(fn (EndUserPo $p) => ['id' => $p->id, 'ref' => $p->reference(), 'poNumber' => $p->po_number, 'organisation' => $p->organisation])->all(),
            'order' => ['number' => $o->orderNumber(), 'status' => DealerOrderRules::label($o->shownStatus())],
            'units' => $units->map(fn ($u) => [...$u,
                'dealerPrice' => isset($prices[$u['item']]) ? (float) $prices[$u['item']]->unit_price : null,
                'endUserPrice' => $u['endUserPrice'] ?? (isset($prices[$u['item']]) && $prices[$u['item']]->end_user_price !== null ? (float) $prices[$u['item']]->end_user_price : null),
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $units
     * @return array<string, mixed>
     */
    private function directChain(OrderRequest $r, Collection $units): array
    {
        $prices = $r->proforma->lines->keyBy('item_code');

        return [
            'kind' => 'direct',
            'title' => "Customer PO {$r->po_number} · {$r->account->name}",
            'link' => "/orders/{$r->id}",
            'opportunity' => ['id' => $r->opportunity->id, 'title' => $r->opportunity->title],
            'quotation' => ['id' => $r->proforma->id, 'label' => "{$r->proforma->quote_no} v{$r->proforma->version}"],
            'dealerPo' => null,
            'endUserPos' => [],
            'order' => ['number' => $r->orderNumber(), 'status' => $r->statusLabel()],
            'units' => $units->map(fn ($u) => [...$u, 'dealerPrice' => null,
                'endUserPrice' => isset($prices[$u['item']]) ? (float) $prices[$u['item']]->net_unit : null, 'endUser' => $r->account->name])->values()->all(),
        ];
    }

    /**
     * SAP units with the CRM's allocation and installation.
     *
     * @param  list<array<string, mixed>>  $units
     * @return list<array<string, mixed>>
     */
    private function describe(array $units): array
    {
        $cards = array_column($units, 'card');
        $allocations = SerialAllocation::whereIn('sap_card', $cards)->with('poLine.po')->get()->keyBy('sap_card');
        $installations = Installation::whereIn('sap_card', $cards)->with('job')->get()->keyBy('sap_card');

        return array_map(function ($u) use ($allocations, $installations) {
            $a = $allocations[$u['card']] ?? null;
            $i = $installations[$u['card']] ?? null;

            return [
                ...$u,
                'deliveredOn' => date('d M Y', strtotime($u['delivered'])),
                'placeholder' => SerialRules::looksLikePlaceholder($u['serial']),
                'allocation' => $a === null ? null : ['id' => $a->id, 'poLineId' => $a->end_user_po_line_id, 'po' => ['id' => $a->poLine->po->id, 'ref' => $a->poLine->po->reference(), 'poNumber' => $a->poLine->po->po_number]],
                'endUser' => $a?->poLine->po->organisation,
                'endUserPrice' => $a === null ? null : (float) $a->poLine->unit_price,
                'installation' => $i === null ? null : ['id' => $i->id, 'ref' => $i->reference(), 'on' => $i->installed_on->format('d M Y'),
                    'location' => $i->location, 'posted' => $i->job?->status === QueueStatus::Posted],
                'installed' => $u['installed'] || $i !== null,
            ];
        }, $units);
    }

    /**
     * The order's sales order in SAP (DocEntry), once posted.
     */
    private function orderEntry(DealerOrder|OrderRequest $order): ?int
    {
        return $order->orderNumber() === null ? null : (int) $order->job->sap_key;
    }

    /**
     * The unit, checked against SAP: it must have been delivered on this order.
     *
     * @return array{card: int, order: int, item: string, name: string, serial: string, deliveryNo: int, delivered: string, installed: bool, customer: string, directCustomer: string|null}
     */
    private function unitOf(DealerOrder|OrderRequest $order, int $card, string $field): array
    {
        $entry = $this->orderEntry($order);
        if ($entry === null) {
            throw ValidationException::withMessages([$field => 'The sales order is not in SAP yet.']);
        }
        try {
            $units = $this->sap->forOrders([$entry]);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'SAP could not be read just now. Try again in a few minutes.']);
        }
        $unit = collect($units)->firstWhere('card', $card);
        if ($unit === null) {
            throw ValidationException::withMessages([$field => 'This unit was not delivered on this order.']);
        }

        return $unit;
    }
}
