<?php

namespace App\Http\Controllers;

use App\Domain\Leads\LeadFlow;
use App\Domain\Quotations\LinePrice;
use App\Domain\Quotations\QuoteCategory;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Models\SapItem;
use App\Models\User;
use App\Services\QuoteApprovals;
use App\Services\Quotes;
use App\Support\Like;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Quotations list and builder (docs/SPEC.md section 9; screens from the accepted prototype).
 * MSP reaches only roles that may see it; cost and margin reach only the NSM (section 3.2).
 */
class QuoteController extends Controller
{
    private const PAGE_SIZE = 40;

    private const FILTERS = ['all', 'draft', 'pi', 'budgetary'];

    public function __construct(
        private readonly Quotes $quotes,
        private readonly QuoteApprovals $approvals,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'all';

        $versions = QuoteVersion::query()->visibleTo($user)
            ->when($filter === 'draft', fn (Builder $q) => $q->where('status', QuoteVersion::DRAFT))
            ->when($filter === 'pi', fn (Builder $q) => $q->where('category', 'PI'))
            ->when($filter === 'budgetary', fn (Builder $q) => $q->where('category', 'BQ'))
            ->with(['opportunity.account:id,name', 'opportunity.principal:id,name', 'creator:id,name'])
            ->orderByDesc('updated_at')
            ->paginate(self::PAGE_SIZE)->withQueryString()
            ->through(fn (QuoteVersion $v) => [
                'id' => $v->id,
                'number' => $v->quote_no,
                'version' => $v->version,
                'account' => $v->opportunity->account->name,
                'principal' => $v->opportunity->principal->name,
                'belowMsp' => $user->role->seesMsp() ? $v->lines_below_msp : null,
                'category' => $v->categoryLabel(),
                'owner' => $v->creator?->name,
                'value' => (float) $v->total_net,
                'route' => $v->route_summary,
                'status' => $v->statusLabel(),
            ]);

        return Inertia::render('Quotations/Index', ['versions' => $versions, 'filter' => $filter]);
    }

    /**
     * Start a new version on an opportunity.
     */
    public function store(Request $request, int $opportunity): RedirectResponse
    {
        $o = Opportunity::query()->visibleTo($request->user())->findOrFail($opportunity);
        abort_unless($this->mayWork($request->user(), $o), 403);
        $data = $request->validate(['category' => ['required', Rule::enum(QuoteCategory::class)]]);

        $v = $this->quotes->newVersion($request->user(), $o, QuoteCategory::from($data['category']));

        return redirect()->route('quotations.show', $v)->with('status', "{$v->quote_no} v{$v->version} started as {$v->categoryLabel()}.");
    }

    public function show(Request $request, int $version): Response
    {
        $user = $request->user();
        $v = $this->visible($request, $version)->load(['lines', 'opportunity.account:id,name', 'opportunity.principal.bands', 'creator:id,name', 'approvals.by:id,name']);
        $seesMsp = $user->role->seesMsp();
        $seesMargin = $user->role->seesMargin();

        $lines = $v->lines->values()->map(function (QuoteLine $l) use ($seesMsp, $seesMargin) {
            $p = LinePrice::of((float) $l->mrp, (float) $l->discount_percent, (float) $l->quantity);

            return [
                'itemCode' => $l->item_code,
                'name' => $l->name,
                'partNumber' => $l->part_number,
                'quantity' => (float) $l->quantity,
                'mrp' => (float) $l->mrp,
                'discountPercent' => (float) $l->discount_percent,
                'discountAmount' => $p->discountAmount,
                'netUnit' => (float) $l->net_unit,
                'netTotal' => (float) $l->net_total,
                // only for roles that may see them; never printed
                'msp' => $seesMsp && $l->msp !== null ? (float) $l->msp : null,
                'belowMspPercent' => $seesMsp ? (float) $l->below_msp_percent : null,
                'mspReason' => $seesMsp ? $l->msp_reason : null,
                'marginPercent' => $seesMargin ? $p->marginPercent($l->getAttribute('cost') === null ? null : (float) $l->getAttribute('cost')) : null,
            ];
        });

        $versions = QuoteVersion::where('opportunity_id', $v->opportunity_id)->orderByDesc('version')->get(['id', 'version', 'category', 'dq_sequence', 'status', 'total_net']);

        return Inertia::render('Quotations/Show', [
            'version' => [
                'id' => $v->id,
                'number' => $v->quote_no,
                'version' => $v->version,
                'category' => $v->category->value,
                'categoryLabel' => $v->categoryLabel(),
                'status' => $v->status,
                'statusLabel' => $v->statusLabel(),
                'route' => $v->route_summary,
                'blocked' => $v->blocked_reason,
                'totalMrp' => (float) $v->total_mrp,
                'totalNet' => (float) $v->total_net,
                'belowMsp' => $seesMsp ? $v->lines_below_msp : null,
                'missingMspReasons' => $seesMsp ? $this->quotes->missingMspReasons($v) : [],
                'remarks' => $v->remarks,
                'opportunity' => ['id' => $v->opportunity_id, 'title' => $v->opportunity->title, 'account' => $v->opportunity->account->name, 'principal' => $v->opportunity->principal->name],
                'bands' => collect($v->opportunity->principal->routingBands())->map(fn ($b) => ($b['upTo'] === null ? 'above' : "up to {$b['upTo']}%").' '.($b['approver']?->label() ?? 'Sales Exec'))->join(' · '),
                'lines' => $lines,
                'others' => $versions->map(fn ($o) => ['id' => $o->id, 'label' => "v{$o->version} · ".$o->categoryLabel().' · '.$o->statusLabel(), 'current' => $o->id === $v->id]),
            ],
            'seesMsp' => $seesMsp,
            'seesMargin' => $seesMargin,
            'canEdit' => QuoteWorkflow::editable($v->status) && $this->mayWork($user, $v->opportunity),
            'canSubmit' => QuoteWorkflow::editable($v->status) && $this->mayWork($user, $v->opportunity),
            'canIssue' => $v->status === QuoteWorkflow::APPROVED && $this->mayWork($user, $v->opportunity),
            'canDecide' => $this->approvals->mayDecide($user, $v),
            'history' => $v->approvals->sortByDesc('id')->values()->map(fn ($a) => [
                'at' => $a->created_at->format('d M Y, H:i'),
                'by' => $a->by?->name ?? '—',
                'text' => match ($a->action) {
                    'submitted' => 'Submitted for approval',
                    'approve' => "Approved ({$a->step_role})",
                    'reject' => "Rejected ({$a->step_role})",
                    'send_back' => "Sent back ({$a->step_role})",
                    'forward' => 'Forwarded to the NSM',
                    'issued' => 'Issued',
                    default => $a->action,
                },
                'remarks' => $a->remarks,
            ]),
            'validUntil' => $v->valid_until?->format('d M Y'),
            'rmMspLimit' => (float) config('crm.rm_msp_limit_percent'),
        ]);
    }

    public function update(Request $request, int $version): RedirectResponse
    {
        $v = $this->visible($request, $version)->load('opportunity', 'lines');
        abort_unless($this->mayWork($request->user(), $v->opportunity), 403);

        $data = $request->validate([
            'lines' => ['present', 'array', 'max:200'],
            'lines.*.item_code' => ['required', 'string', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'lines.*.msp_reason' => ['nullable', 'string', 'max:250'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], ['lines.*.item_code.distinct' => 'This item is on the quotation twice. Change the quantity instead.']);

        $this->quotes->saveLines($v, $data['lines'], $data['remarks'] ?? null);

        return back()->with('status', 'Saved. Prices and approval route recalculated.');
    }

    public function submit(Request $request, int $version): RedirectResponse
    {
        $v = $this->visible($request, $version)->load('opportunity');
        abort_unless($this->mayWork($request->user(), $v->opportunity), 403);

        $this->approvals->submit($request->user(), $v);
        $v->refresh();

        return back()->with('status', $v->status === QuoteWorkflow::APPROVED
            ? 'No approval needed: the quotation is approved. You can issue it.'
            : "Submitted. It is now {$v->statusLabel()}; you will be told when it is decided.");
    }

    public function issue(Request $request, int $version): RedirectResponse
    {
        $v = $this->visible($request, $version)->load('opportunity.account');
        abort_unless($this->mayWork($request->user(), $v->opportunity), 403);

        $this->approvals->issue($request->user(), $v);

        return back()->with('status', 'Issued. It is on its way to SAP; print it from here.');
    }

    /**
     * The printed quotation: MRP, discount and net only, never MSP or cost (section 9.5).
     * Anything not issued carries a "Not valid" watermark.
     */
    public function print(Request $request, int $version): View
    {
        $v = $this->visible($request, $version)->load(['lines', 'opportunity.account', 'opportunity.principal', 'creator:id,name,email,mobile']);

        return view('quotations.print', ['v' => $v, 'valid' => $v->status === QuoteWorkflow::ISSUED]);
    }

    /**
     * Items of the opportunity's principal for the item picker. MSP only for roles that see it.
     */
    public function items(Request $request, int $version): JsonResponse
    {
        $v = $this->visible($request, $version)->load('opportunity.principal');
        $q = trim((string) $request->query('q', ''));
        $seesMsp = $request->user()->role->seesMsp();

        $items = SapItem::where('principal_code', $v->opportunity->principal->code)->where('active', true)
            ->when($q !== '', fn ($b) => $b->where(fn ($b) => $b->where('name', 'like', Like::contains($q))->orWhere('item_code', 'like', Like::contains($q))->orWhere('part_number', 'like', Like::contains($q))))
            ->orderBy('name')->limit(25)->get()
            ->map(fn (SapItem $i) => [
                'itemCode' => $i->item_code, 'name' => $i->name, 'partNumber' => $i->part_number,
                'mrp' => (float) $i->mrp, 'msp' => $seesMsp && $i->msp !== null ? (float) $i->msp : null,
            ]);

        return response()->json($items);
    }

    private function mayWork(User $user, Opportunity $o): bool
    {
        return $user->role->maySell() && $o->stage->isOpen() && ($o->owner_id === $user->id || LeadFlow::mayAssign($user->role));
    }

    private function visible(Request $request, int $id): QuoteVersion
    {
        return QuoteVersion::query()->visibleTo($request->user())->findOrFail($id);
    }
}
