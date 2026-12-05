<?php

namespace App\Http\Controllers;

use App\Domain\Dealers\DealerLinks;
use App\Domain\Dealers\DealerOrderRules;
use App\Domain\Identity\Role;
use App\Models\DealerOrder;
use App\Models\DealerOrderEvent;
use App\Models\DealerOrderLine;
use App\Models\DealerOrderLink;
use App\Models\EndUserPo;
use App\Models\EndUserPoLine;
use App\Models\Opportunity;
use App\Models\SapItem;
use App\Models\User;
use App\Services\DealerOrders;
use App\Services\DealerPrices;
use App\Support\Like;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dealer orders and end-user POs (docs/SPEC.md section 12).
 */
class DealerOrderController extends Controller
{
    /** Roles that raise dealer orders and end-user POs: Healthware for a dealer, or the dealer itself in the portal. */
    private const RAISERS = [Role::Exec, Role::Rm, Role::Nsm, Role::Support, Role::Dealer];

    public function __construct(private readonly DealerOrders $dealerOrders) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $orders = DealerOrder::query()->visibleTo($user)->with(['job', 'owner:id,name'])->latest('id')->limit(200)->get();
        $pos = EndUserPo::query()->visibleTo($user)->with('lines.links')->latest('id')->limit(200)->get();
        // what waits for this user, from every order they may decide, not only the latest 200
        $waiting = DealerOrder::where('company', $user->company)->where('status', DealerOrderRules::PENDING)->with('owner:id,name')->limit(500)->get()
            ->filter(fn (DealerOrder $o) => $this->dealerOrders->mayDecide($user, $o));
        $holds = $user->hasRole(Role::Finance)
            ? DealerOrder::where('company', $user->company)->where('status', DealerOrderRules::CREDIT_HOLD)->with('owner:id,name')->limit(100)->get()
            : collect();

        return Inertia::render('DealerOrders/Index', [
            'orders' => $orders->map(fn (DealerOrder $o) => $this->row($o))->values(),
            'waiting' => $waiting->merge($holds)->map(fn (DealerOrder $o) => $this->row($o))->values(),
            'endUserPos' => $pos->map(fn (EndUserPo $p) => [
                'id' => $p->id, 'ref' => $p->reference(), 'organisation' => $p->organisation, 'endUser' => $p->end_user, 'dealer' => $p->dealer_name,
                'poNumber' => $p->po_number, 'poDate' => $p->po_date->format('d M Y'), 'total' => (float) $p->total,
                'linked' => $this->linkedShare($p),
            ])->values(),
            'canRaise' => $this->mayRaise($user),
            'portal' => $user->role === Role::Dealer,
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        abort_unless($this->mayRaise($user), 403);
        $opportunity = $this->opportunityFrom($request);

        return Inertia::render('DealerOrders/Form', [
            'order' => null,
            'opportunity' => $opportunity ? ['id' => $opportunity->id, 'title' => $opportunity->title] : null,
            'dealers' => $this->dealerOptions($user),
            'seesMsp' => $user->role->seesMsp(),
            'ownPrices' => $user->role === Role::Dealer,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->mayRaise($user), 403);
        $data = $this->validated($request, true);
        $o = $this->dealerOrders->create($user, $data, $data['lines'], $request->file('po_file'));

        return redirect()->route('dealer-orders.show', $o->id)->with('status', "Dealer order {$o->reference()} sent for approval.");
    }

    public function show(Request $request, int $order): Response
    {
        $user = $request->user();
        $o = $this->visible($request, $order)->load(['lines.links.poLine.po', 'events.by:id,name', 'owner:id,name', 'job', 'opportunity:id,title']);
        $seesMsp = $user->role->seesMsp();

        return Inertia::render('DealerOrders/Show', [
            'order' => [
                ...$this->row($o),
                'poDate' => $o->po_date->format('d M Y'),
                'deliverBy' => $o->deliver_by->format('d M Y'),
                'fileName' => $o->po_file_name,
                'approver' => $o->approver_role === Role::Nsm ? 'NSM' : 'Regional Manager',
                'remarks' => $o->remarks,
                'overdue' => $o->overdue ?? [],
                'overdueDays' => (int) config('crm.credit_hold_overdue_days'),
                'endUserPos' => $o->end_user_pos,
                // a dealer does not see Healthware's opportunities
                'opportunity' => $o->opportunity && $user->role !== Role::Dealer ? ['id' => $o->opportunity->id, 'title' => $o->opportunity->title] : null,
                'postingError' => $o->job?->status?->value === 'failed' ? $o->job->error : null,
                'lines' => $o->lines->map(fn (DealerOrderLine $l) => [
                    'id' => $l->id, 'itemCode' => $l->item_code, 'name' => $l->name, 'partNumber' => $l->part_number,
                    'quantity' => (float) $l->quantity, 'mrp' => (float) $l->mrp, 'msp' => $seesMsp && $l->msp !== null ? (float) $l->msp : null,
                    'price' => (float) $l->unit_price, 'endUserPrice' => $l->end_user_price === null ? null : (float) $l->end_user_price,
                    // never for a dealer, who must not learn MSP by probing prices
                    'belowMsp' => $seesMsp && $l->msp !== null && (float) $l->unit_price < (float) $l->msp,
                    'linked' => (float) $l->links->sum('quantity'),
                    'links' => $l->links->map(fn (DealerOrderLink $k) => ['id' => $k->id, 'quantity' => (float) $k->quantity, 'po' => ['id' => $k->poLine->po->id, 'ref' => $k->poLine->po->reference(), 'organisation' => $k->poLine->po->organisation, 'poNumber' => $k->poLine->po->po_number]])->values(),
                ])->values(),
                'history' => $o->events->map(fn (DealerOrderEvent $e) => ['action' => $this->eventLabel($e->action), 'by' => $e->by?->name ?? 'System', 'at' => $e->created_at?->format('d M Y, H:i'), 'remarks' => $e->remarks])->values(),
            ],
            'canDecide' => $this->dealerOrders->mayDecide($user, $o),
            'canRelease' => $user->hasRole(Role::Finance) && $o->status === DealerOrderRules::CREDIT_HOLD,
            'canEdit' => DealerOrderRules::editable($o->status) && $o->owner_id === $user->id,
            'missingRates' => $o->status === DealerOrderRules::PENDING ? $this->dealerOrders->itemsWithoutRate($o) : [],
            'serials' => SerialController::panel($user, $o),
        ]);
    }

    public function edit(Request $request, int $order): Response
    {
        $user = $request->user();
        $o = $this->visible($request, $order)->load('lines', 'opportunity:id,title');
        abort_unless(DealerOrderRules::editable($o->status) && $o->owner_id === $user->id, 403);

        return Inertia::render('DealerOrders/Form', [
            'order' => [
                'id' => $o->id, 'ref' => $o->reference(), 'dealer' => $o->dealer_card_code, 'dealerName' => $o->dealer_name,
                'poNumber' => $o->po_number, 'poDate' => $o->po_date->toDateString(), 'deliverBy' => $o->deliver_by->toDateString(),
                'fileName' => $o->po_file_name, 'remarks' => $o->remarks,
                'lines' => $o->lines->map(fn ($l) => ['itemCode' => $l->item_code, 'name' => $l->name, 'partNumber' => $l->part_number, 'mrp' => (float) $l->mrp,
                    'msp' => $user->role->seesMsp() && $l->msp !== null ? (float) $l->msp : null, 'quantity' => (float) $l->quantity,
                    'price' => (float) $l->unit_price, 'endUserPrice' => $l->end_user_price === null ? null : (float) $l->end_user_price])->values(),
            ],
            'opportunity' => $o->opportunity ? ['id' => $o->opportunity->id, 'title' => $o->opportunity->title] : null,
            'dealers' => [],
            'seesMsp' => $user->role->seesMsp(),
            'ownPrices' => $user->role === Role::Dealer,
        ]);
    }

    public function update(Request $request, int $order): RedirectResponse
    {
        $o = $this->visible($request, $order);
        $data = $this->validated($request, false);
        $this->dealerOrders->resubmit($request->user(), $o, $data, $data['lines'], $request->file('po_file'));

        return redirect()->route('dealer-orders.show', $o->id)->with('status', 'Corrected and sent for approval again.');
    }

    public function decide(Request $request, int $order): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'return', 'reject'])], 'remarks' => ['nullable', 'string', 'max:500']]);
        $o = $this->visible($request, $order);
        $this->dealerOrders->decide($request->user(), $o, $data['action'], $data['remarks'] ?? null);

        return back()->with('status', match ($o->fresh()->status) {
            DealerOrderRules::QUEUED => 'Approved. The sales order is on its way to SAP.',
            DealerOrderRules::CREDIT_HOLD => 'Approved, but the dealer has invoices overdue: it waits for Finance.',
            DealerOrderRules::RETURNED => 'Returned for correction.',
            default => 'Rejected.',
        });
    }

    public function hold(Request $request, int $order): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['release', 'reject'])], 'remarks' => ['nullable', 'string', 'max:500']]);
        $this->dealerOrders->decideHold($request->user(), $this->visible($request, $order), $data['action'], $data['remarks'] ?? null);

        return back()->with('status', $data['action'] === 'release' ? 'Released. The sales order is on its way to SAP.' : 'Order rejected.');
    }

    public function poFile(Request $request, int $order): StreamedResponse
    {
        $o = $this->visible($request, $order);

        return Storage::disk('local')->download($o->po_file, $o->po_file_name);
    }

    /**
     * Items for a dealer order or end-user PO line: any principal.
     */
    public function items(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $user = $request->user();
        $seesMsp = $user->role->seesMsp();
        $items = SapItem::where('company', $user->company)->where('active', true)
            ->when($q !== '', fn ($b) => $b->where(fn ($b) => $b->where('name', 'like', Like::contains($q))->orWhere('item_code', 'like', Like::contains($q))->orWhere('part_number', 'like', Like::contains($q))))
            ->orderBy('name')->limit(25)->get();
        $dealerPrices = [];
        if ($user->role === Role::Dealer) {
            try {
                $dealerPrices = app(DealerPrices::class)->prices((string) $user->dealer_card_code, $items->pluck('item_code')->all());
            } catch (\Throwable) {
                $dealerPrices = [];
            }
        }

        return response()->json($items->map(fn (SapItem $i) => ['itemCode' => $i->item_code, 'name' => $i->name, 'partNumber' => $i->part_number, 'mrp' => (float) $i->mrp,
            'msp' => $seesMsp && $i->msp !== null ? (float) $i->msp : null,
            'dealerPrice' => $user->role === Role::Dealer ? ($dealerPrices[$i->item_code] ?? null) : null]));
    }

    public function createPo(Request $request): Response
    {
        $user = $request->user();
        abort_unless($this->mayRaise($user), 403);
        $opportunity = $this->opportunityFrom($request)?->load('account:id,name,address,city');

        return Inertia::render('DealerOrders/EndUserPoForm', [
            'opportunity' => $opportunity ? ['id' => $opportunity->id, 'title' => $opportunity->title, 'organisation' => $opportunity->account->name,
                'address' => trim($opportunity->account->address.', '.$opportunity->account->city), 'contact' => $opportunity->contact()] : null,
            'dealers' => $this->dealerOptions($user),
        ]);
    }

    public function storePo(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->mayRaise($user), 403);
        $data = $request->validate([
            'dealer_card_code' => [$user->role === Role::Dealer ? 'nullable' : 'required', 'string', 'max:15'],
            'opportunity_id' => ['nullable', 'integer'],
            'end_user' => ['required', 'string', 'max:120'],
            'organisation' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:250'],
            'po_number' => ['required', 'string', 'max:60'],
            'po_date' => ['required', 'date', 'before_or_equal:today'],
            'po_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.item_code' => ['required', 'string', 'max:50'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.unit_price' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
        ], [], ['po_file' => 'end-user PO file', 'dealer_card_code' => 'dealer']);
        $po = $this->dealerOrders->createEndUserPo($user, $data, $data['lines'], $request->file('po_file'));

        return redirect()->route('dealer-orders.po', $po->id)->with('status', "End-user PO {$po->reference()} recorded. Link it to dealer orders below.");
    }

    public function showPo(Request $request, int $po): Response
    {
        $user = $request->user();
        $p = $this->visiblePo($request, $po)->load(['lines.links.orderLine.order.job', 'opportunity:id,title', 'owner:id,name']);
        // order lines of the same dealer that could serve these lines
        $candidates = DealerOrderLine::whereIn('item_code', $p->lines->pluck('item_code'))
            ->whereIn('dealer_order_id', DealerOrder::query()->visibleTo($user)->where('dealer_card_code', $p->dealer_card_code)
                ->whereIn('status', [DealerOrderRules::PENDING, DealerOrderRules::RETURNED, DealerOrderRules::CREDIT_HOLD, DealerOrderRules::QUEUED])->select('id'))
            ->with('order')->withSum('links', 'quantity')->limit(200)->get();
        $mayLink = $this->mayRaise($user);

        return Inertia::render('DealerOrders/EndUserPo', [
            'po' => [
                'id' => $p->id, 'ref' => $p->reference(), 'dealer' => $p->dealer_name, 'endUser' => $p->end_user, 'organisation' => $p->organisation,
                'address' => $p->address, 'poNumber' => $p->po_number, 'poDate' => $p->po_date->format('d M Y'), 'fileName' => $p->po_file_name,
                'total' => (float) $p->total, 'by' => $p->owner->name, 'at' => $p->created_at->format('d M Y'),
                'opportunity' => $p->opportunity && $user->role !== Role::Dealer ? ['id' => $p->opportunity->id, 'title' => $p->opportunity->title] : null,
                'lines' => $p->lines->map(fn (EndUserPoLine $l) => [
                    'id' => $l->id, 'itemCode' => $l->item_code, 'name' => $l->name, 'quantity' => (float) $l->quantity, 'price' => (float) $l->unit_price,
                    'unlinked' => DealerLinks::remaining((float) $l->quantity, (float) $l->links->sum('quantity')),
                    'links' => $l->links->map(fn (DealerOrderLink $k) => ['id' => $k->id, 'quantity' => (float) $k->quantity,
                        'order' => ['id' => $k->orderLine->order->id, 'ref' => $k->orderLine->order->reference(), 'status' => DealerOrderRules::label($k->orderLine->order->shownStatus())],
                        'canUnlink' => $mayLink && $k->orderLine->order->orderNumber() === null])->values(),
                    'candidates' => $mayLink ? $candidates->where('item_code', $l->item_code)->map(fn (DealerOrderLine $c) => [
                        'id' => $c->id, 'label' => "{$c->order->reference()} · PO {$c->order->po_number} · ".DealerOrderRules::label($c->order->shownStatus()),
                        'left' => DealerLinks::remaining((float) $c->quantity, (float) $c->links_sum_quantity),
                    ])->filter(fn ($c) => $c['left'] > 0)->values() : [],
                ])->values(),
            ],
            'canLink' => $mayLink,
        ]);
    }

    public function link(Request $request, int $po, int $line): RedirectResponse
    {
        abort_unless($this->mayRaise($request->user()), 403);
        $p = $this->visiblePo($request, $po);
        $poLine = $p->lines()->findOrFail($line);
        $data = $request->validate(['order_line_id' => ['required', 'integer'], 'quantity' => ['required', 'numeric']]);
        $this->dealerOrders->link($request->user(), $poLine, (int) $data['order_line_id'], (float) $data['quantity']);

        return back()->with('status', 'Linked.');
    }

    public function unlink(Request $request, int $link): RedirectResponse
    {
        abort_unless($this->mayRaise($request->user()), 403);
        $k = DealerOrderLink::with('orderLine.order.job', 'poLine')->findOrFail($link);
        $this->visiblePo($request, $k->poLine->end_user_po_id);
        $this->dealerOrders->unlink($k);

        return back()->with('status', 'Unlinked.');
    }

    public function poFileOfEndUser(Request $request, int $po): StreamedResponse
    {
        $p = $this->visiblePo($request, $po);

        return Storage::disk('local')->download($p->po_file, $p->po_file_name);
    }

    /**
     * Dealer orders and end-user POs of a dealer opportunity, for its screen.
     *
     * @return array<string, mixed>
     */
    public static function forOpportunity(User $user, Opportunity $o, bool $mayWork): array
    {
        $pos = EndUserPo::where('opportunity_id', $o->id)->with('lines.links.orderLine.order.job')->get();
        $orders = DealerOrder::where('opportunity_id', $o->id)
            ->orWhereIn('id', DealerOrderLine::whereIn('id', DealerOrderLink::whereIn('end_user_po_line_id', $pos->flatMap->lines->pluck('id'))->select('dealer_order_line_id'))->select('dealer_order_id'))
            ->with('job')->get();

        return [
            'endUserPos' => $pos->map(fn (EndUserPo $p) => ['id' => $p->id, 'ref' => $p->reference(), 'poNumber' => $p->po_number, 'dealer' => $p->dealer_name, 'total' => (float) $p->total])->values(),
            'orders' => $orders->map(fn (DealerOrder $d) => ['id' => $d->id, 'ref' => $d->reference(), 'dealer' => $d->dealer_name, 'total' => (float) $d->total,
                'status' => DealerOrderRules::label($d->shownStatus()), 'orderNumber' => $d->orderNumber()])->values(),
            'canRaise' => $mayWork && $o->stage->isOpen() && in_array($user->role, self::RAISERS, true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(DealerOrder $o): array
    {
        return [
            'id' => $o->id, 'ref' => $o->reference(), 'dealer' => $o->dealer_name, 'poNumber' => $o->po_number, 'total' => (float) $o->total,
            'status' => $o->shownStatus(), 'statusLabel' => DealerOrderRules::label($o->shownStatus()), 'orderNumber' => $o->orderNumber(),
            'by' => $o->owner?->name, 'at' => $o->created_at->format('d M Y'),
        ];
    }

    private function linkedShare(EndUserPo $p): string
    {
        $q = (float) $p->lines->sum('quantity');
        $linked = (float) $p->lines->sum(fn ($l) => $l->links->sum('quantity'));

        return $linked <= 0 ? 'Not linked' : ($linked >= $q ? 'Fully linked' : 'Partly linked');
    }

    private function eventLabel(string $action): string
    {
        return match ($action) {
            'submitted' => 'Sent for approval', 'resubmitted' => 'Corrected and sent again', 'approved' => 'Approved', 'returned' => 'Returned for correction',
            'rejected' => 'Rejected', 'released' => 'Credit hold released', 'queued' => 'Sales order queued for SAP', default => $action,
        };
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    private function dealerOptions(User $user): array
    {
        return $this->dealerOrders->dealers($user->company)
            ->when($user->role === Role::Dealer, fn ($c) => $c->where('card_code', $user->dealer_card_code))->map(fn ($d) => ['code' => $d->card_code, 'label' => $d->name.($d->city ? " · {$d->city}" : '')])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $new): array
    {
        return $request->validate([
            ...($new ? ['dealer_card_code' => [$request->user()->role === Role::Dealer ? 'nullable' : 'required', 'string', 'max:15'], 'opportunity_id' => ['nullable', 'integer']] : []),
            'po_number' => ['required', 'string', 'max:60'],
            'po_date' => ['required', 'date', 'before_or_equal:today'],
            'deliver_by' => ['required', 'date', 'after_or_equal:today'],
            'po_file' => [$new ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.item_code' => ['required', 'string', 'max:50'],
            'lines.*.quantity' => ['required', 'numeric', 'max:100000'],
            // a dealer's price comes from its SAP price list, never from the form
            'lines.*.unit_price' => [$request->user()->role === Role::Dealer ? 'nullable' : 'required', 'numeric', 'min:0', 'max:9999999999'],
            'lines.*.end_user_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [], ['po_file' => 'dealer PO file', 'dealer_card_code' => 'dealer', 'deliver_by' => 'delivery date']);
    }

    private function mayRaise(User $user): bool
    {
        return in_array($user->role, self::RAISERS, true);
    }

    private function opportunityFrom(Request $request): ?Opportunity
    {
        if (! $request->filled('opportunity')) {
            return null;
        }

        return Opportunity::query()->visibleTo($request->user())->where('channel', 'dealer')->findOrFail($request->integer('opportunity'));
    }

    private function visible(Request $request, int $id): DealerOrder
    {
        return DealerOrder::query()->visibleTo($request->user())->findOrFail($id);
    }

    private function visiblePo(Request $request, int $id): EndUserPo
    {
        return EndUserPo::query()->visibleTo($request->user())->findOrFail($id);
    }
}
