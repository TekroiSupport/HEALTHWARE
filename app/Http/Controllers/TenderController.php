<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Tenders\TenderRules;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\LibraryItem;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Tender;
use App\Models\TenderClause;
use App\Models\TenderLogEntry;
use App\Models\User;
use App\Services\Tenders;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tenders (docs/SPEC.md section 23.4; prototype "Tenders"): capture, go / no-go, key dates and
 * reminders, the compliance matrix, the log of queries and representations, EMD and the result.
 */
class TenderController extends Controller
{
    public function __construct(private readonly Tenders $tenders) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $view = in_array($request->query('view'), ['open', 'closed', 'all'], true) ? $request->query('view') : 'open';
        $q = trim((string) $request->query('q', ''));
        $base = Tender::query()->visibleTo($user);
        $list = (clone $base)
            ->when($view === 'open', fn (Builder $b) => $b->whereIn('stage', TenderRules::OPEN))
            ->when($view === 'closed', fn (Builder $b) => $b->whereNotIn('stage', TenderRules::OPEN))
            ->when($request->integer('owner'), fn (Builder $b, $o) => $b->where('owner_id', $o))
            ->when($request->integer('region'), fn (Builder $b, $r) => $b->whereIn('account_id', Account::whereIn('cluster_id', Cluster::where('region_id', $r)->select('id'))->select('id')))
            ->when($q !== '', fn (Builder $b) => $b->where(fn ($w) => $w->where('reference', 'like', Like::contains($q))->orWhere('title', 'like', Like::contains($q))))
            ->with(['account:id,name,city,cluster_id', 'account.cluster.region:id,name', 'owner:id,name'])
            ->orderByRaw('CASE WHEN bid_due_on IS NULL THEN 1 ELSE 0 END')->orderBy('bid_due_on')->orderByDesc('id')->limit(300)->get();
        $portals = $this->labels(LookupList::TenderPortal);

        // the prototype's views by region (NSM) and by person (RM)
        $groupBy = $user->dataScope()->isEverything() ? 'region' : 'owner';
        $groups = $list->groupBy(fn (Tender $t) => $groupBy === 'region' ? ($t->account->cluster?->region?->name ?? '—') : $t->owner->name)
            ->map(fn ($g, $name) => ['name' => $name, 'count' => $g->count(), 'value' => (float) $g->sum('estimated_value'),
                'dueSoon' => $g->filter(fn ($t) => $t->bid_due_on && $t->bid_due_on->between(today(), today()->addDays(7)))->count()])->sortByDesc('value')->values();

        return Inertia::render('Tenders/Index', [
            'tenders' => $list->map(fn (Tender $t) => [
                'id' => $t->id, 'portal' => $portals[$t->portal] ?? $t->portal, 'reference' => $t->reference, 'title' => $t->title,
                'buyer' => $t->account->name.' · '.$t->account->city, 'value' => $t->estimated_value, 'owner' => $t->owner->name,
                'stage' => $t->stage, 'stageLabel' => TenderRules::label($t->stage),
                'due' => $t->bid_due_on?->format('D j M Y'), 'dueInDays' => $t->bid_due_on ? (int) today()->diffInDays($t->bid_due_on, false) : null,
                'waitsForMe' => $this->tenders->mayDecide($user, $t),
            ]),
            'groups' => $groups, 'groupBy' => $groupBy,
            'filters' => ['view' => $view, 'q' => $q, 'owner' => $request->integer('owner') ?: null, 'region' => $request->integer('region') ?: null],
            'canCapture' => $user->role->maySell() && $user->role !== Role::ClinicalApps,
            'options' => $this->formOptions($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $this->validated($request, $user);
        $t = $this->tenders->capture($user, $data);

        return redirect()->route('tenders.show', $t)->with('status', 'Tender captured. Fill the compliance matrix, then recommend go or no-go.');
    }

    public function show(Request $request, int $tender): Response
    {
        $user = $request->user();
        $t = $this->visible($request, $tender)->load(['account:id,name,city', 'owner:id,name,manager_id', 'opportunity:id,title,stage', 'principal:id,name',
            'clauses.source:id,title', 'log', 'bids']);
        $c = TenderRules::compliance($t->clauses->pluck('status')->all());
        $labels = ['portal' => $this->labels(LookupList::TenderPortal), 'product' => $this->labels(LookupList::ProductCategory)];
        $mayWork = $this->mayWork($user, $t);

        return Inertia::render('Tenders/Show', [
            'tender' => [
                'id' => $t->id, 'portal' => $labels['portal'][$t->portal] ?? $t->portal, 'reference' => $t->reference, 'title' => $t->title,
                'buyer' => ['id' => $t->account_id, 'name' => $t->account->name.' · '.$t->account->city],
                'item' => $t->item, 'quantity' => $t->quantity, 'value' => $t->estimated_value,
                'principal' => $t->principal?->name, 'product' => $labels['product'][$t->product] ?? $t->product,
                'owner' => $t->owner->name, 'opportunity' => $t->opportunity ? ['id' => $t->opportunity->id, 'title' => $t->opportunity->title] : null,
                'stage' => $t->stage, 'stageLabel' => TenderRules::label($t->stage), 'open' => TenderRules::isOpen($t->stage),
                'dates' => collect(TenderRules::DATES)->map(fn ($label, $f) => ['field' => $f, 'label' => $label, 'date' => $t->{$f}?->format('D j M Y'),
                    'value' => $t->{$f}?->toDateString(), 'past' => $t->{$f}?->lt(today()) ?? false])->values(),
                'recommendation' => $t->recommendation, 'recommendationReason' => $t->recommendation_reason, 'approverRole' => $t->approver_role,
                'recommendedBy' => $t->recommended_by ? User::whereKey($t->recommended_by)->value('name') : null,
                'decidedBy' => $t->decided_by ? User::whereKey($t->decided_by)->value('name') : null, 'decisionRemarks' => $t->decision_remarks,
                'checklist' => TenderRules::checklist($c, (bool) ($t->checklist['eligible'] ?? false), (bool) ($t->checklist['emdCapacity'] ?? false), (bool) ($t->checklist['l1Realistic'] ?? false)),
                'checklistAnswers' => $t->checklist ?? ['eligible' => false, 'emdCapacity' => false, 'l1Realistic' => false],
                'compliance' => $c,
                'clauses' => $t->clauses->map(fn (TenderClause $x) => ['id' => $x->id, 'no' => $x->clause_no, 'requirement' => $x->requirement, 'response' => $x->response,
                    'source' => $x->source?->title ?? $x->source_note, 'sourceId' => $x->source_library_item_id, 'sourceNote' => $x->source_note, 'status' => $x->status]),
                'log' => $t->log->map(fn (TenderLogEntry $l) => ['id' => $l->id, 'kind' => $l->kind, 'on' => $l->logged_on->format('j M'), 'clause' => $l->clause_no,
                    'by' => $l->raised_by, 'summary' => $l->summary, 'status' => $l->status, 'due' => $l->response_due_on?->format('j M'),
                    'overdue' => $l->status === 'OPEN' && $l->response_due_on?->lt(today()), 'response' => $l->response]),
                'emd' => ['amount' => $t->emd_amount, 'instrument' => $t->emd_instrument, 'reference' => $t->emd_reference,
                    'validUntil' => $t->emd_valid_until?->toDateString(), 'status' => $t->emd_status, 'statusOn' => $t->emd_status_on?->format('j M Y')],
                'result' => ['ourPrice' => $t->our_price, 'ourRank' => $t->our_rank, 'bids' => $t->bids->map(fn ($b) => ['bidder' => $b->bidder, 'price' => $b->price, 'rank' => $b->rank])],
                'closedReason' => $t->closed_reason, 'closedOn' => $t->closed_on?->format('j M Y'),
                'nsmAbove' => (float) config('crm.tender_nsm_above'),
            ],
            'canWork' => $mayWork,
            'canDecide' => $user->role->maySell() && $this->tenders->mayDecide($user, $t),
            'options' => [
                ...$this->formOptions($user),
                'sources' => LibraryItem::query()->visibleTo($user)->whereNull('retired_at')->whereIn('type', ['SPEC_SHEET', 'BROCHURE', 'CLINICAL_PAPER', 'TENDER_TEMPLATE', 'TRAINING'])
                    ->orderBy('title')->limit(300)->get(['id', 'title']),
                'opportunities' => Opportunity::query()->visibleTo($user)->where('account_id', $t->account_id)->orderByDesc('id')->limit(50)->get(['id', 'title']),
            ],
        ]);
    }

    public function update(Request $request, int $tender): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        $data = $this->validated($request, $request->user(), $t);
        $t->update($data);

        return back()->with('status', 'Tender saved.');
    }

    public function recommend(Request $request, int $tender): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        $data = $request->validate(['recommendation' => ['required', 'in:GO,NO_GO'], 'reason' => ['required', 'string', 'max:2000'],
            'eligible' => ['boolean'], 'emdCapacity' => ['boolean'], 'l1Realistic' => ['boolean']], ['reason.required' => 'Say why.']);
        $this->tenders->recommend($request->user(), $t, $data['recommendation'], $data['reason'],
            ['eligible' => (bool) ($data['eligible'] ?? false), 'emdCapacity' => (bool) ($data['emdCapacity'] ?? false), 'l1Realistic' => (bool) ($data['l1Realistic'] ?? false)]);

        return back()->with('status', 'Sent to the '.$t->fresh()->approver_role.' to decide.');
    }

    public function decide(Request $request, int $tender): RedirectResponse
    {
        $t = $this->visible($request, $tender);
        $data = $request->validate(['agree' => ['required', 'boolean'], 'remarks' => ['nullable', 'string', 'max:500']]);
        $this->tenders->decide($request->user(), $t, (bool) $data['agree'], $data['remarks'] ?? null);

        return back()->with('status', 'Decided: '.TenderRules::label($t->fresh()->stage).'.');
    }

    public function move(Request $request, int $tender): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        $data = $request->validate([
            'to' => ['required', Rule::in([TenderRules::SUBMITTED, TenderRules::TECHNICAL, TenderRules::FINANCIAL, TenderRules::WON, TenderRules::LOST, TenderRules::CANCELLED])],
            'reason' => ['nullable', 'string', 'max:500'],
            'our_price' => ['nullable', 'numeric', 'min:0'], 'our_rank' => ['nullable', 'integer', 'min:1', 'max:50'],
            'bids' => ['nullable', 'array', 'max:20'], 'bids.*.bidder' => ['required', 'string', 'max:100'],
            'bids.*.price' => ['required', 'numeric', 'min:0'], 'bids.*.rank' => ['required', 'integer', 'min:1', 'max:50'],
        ]);
        $in = ['reason' => $data['reason'] ?? null, 'bids' => $data['bids'] ?? []];
        if ($request->has('our_rank')) {
            $in['our_price'] = isset($data['our_price']) ? (float) $data['our_price'] : null;
            $in['our_rank'] = isset($data['our_rank']) ? (int) $data['our_rank'] : null;
        }
        $this->tenders->move($request->user(), $t, $data['to'], $in);

        return back()->with('status', 'Now: '.TenderRules::label($data['to']).'.');
    }

    public function emd(Request $request, int $tender): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        $data = $request->validate([
            'emd_status' => ['required', 'in:NOT_ISSUED,SUBMITTED,REFUNDED,FORFEITED,EXEMPT'],
            'emd_amount' => ['nullable', 'numeric', 'min:0'], 'emd_instrument' => ['nullable', 'in:BG,DD,ONLINE,FDR'],
            'emd_reference' => ['nullable', 'string', 'max:100'], 'emd_valid_until' => ['nullable', 'date'],
        ]);
        $status = $data['emd_status'];
        unset($data['emd_status']);
        $this->tenders->emd($request->user(), $t, $status, $data);

        return back()->with('status', 'EMD saved.');
    }

    public function clauses(Request $request, int $tender): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        // pasted from the tender document: one clause a line, "number <tab or |> requirement"
        $data = $request->validate(['paste' => ['required', 'string', 'max:20000']], ['paste.required' => 'Paste the clauses, one a line.']);
        $sort = (int) $t->clauses()->max('sort');
        $n = 0;
        foreach (preg_split('/\r?\n/', $data['paste']) as $line) {
            $parts = preg_split('/\t|\s*\|\s*/', trim($line), 2);
            if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
                $t->clauses()->create(['clause_no' => mb_substr(trim($parts[0]), 0, 20), 'requirement' => trim($parts[1]), 'sort' => ++$sort]);
                $n++;
            }
        }
        if ($n === 0) {
            return back()->withErrors(['paste' => 'No line had a clause number and a requirement, e.g. "3.1 | Transducers: convex, linear".']);
        }

        return back()->with('status', "{$n} ".($n === 1 ? 'clause' : 'clauses').' added.');
    }

    public function clause(Request $request, int $tender, int $clause): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        $c = $t->clauses()->findOrFail($clause);
        if ($request->isMethod('delete')) {
            $c->delete();

            return back()->with('status', 'Clause removed.');
        }
        $data = $request->validate([
            'response' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in([TenderRules::PENDING, TenderRules::COMPLIED, TenderRules::DEVIATION, TenderRules::NOT_COMPLIED])],
            'source_library_item_id' => ['nullable', 'integer'], 'source_note' => ['nullable', 'string', 'max:150'],
        ]);
        if (! empty($data['source_library_item_id'])) {
            abort_unless(LibraryItem::query()->visibleTo($request->user())->whereKey($data['source_library_item_id'])->exists(), 404);
        }
        if ($data['status'] !== TenderRules::PENDING && blank($data['response'])) {
            return back()->withErrors(['response' => 'Give our response for the clause.']);
        }
        $c->update($data);

        return back()->with('status', "Clause {$c->clause_no} saved.");
    }

    public function logEntry(Request $request, int $tender, ?int $entry = null): RedirectResponse
    {
        $t = $this->workable($request, $tender);
        if ($entry !== null) {
            $e = TenderLogEntry::where('tender_id', $t->id)->findOrFail($entry);
            $data = $request->validate(['status' => ['required', 'in:OPEN,ANSWERED,CLOSED'], 'response' => ['nullable', 'string', 'max:2000']]);
            $e->update($data);

            return back()->with('status', 'Log updated.');
        }
        $data = $request->validate([
            'kind' => ['required', 'in:PRE_BID_QUERY,REPRESENTATION,CORRIGENDUM'], 'logged_on' => ['required', 'date', 'before_or_equal:today'],
            'clause_no' => ['nullable', 'string', 'max:20'], 'raised_by' => ['required', 'string', 'max:100'], 'summary' => ['required', 'string', 'max:2000'],
            'response_due_on' => ['nullable', 'date'],
        ]);
        $t->log()->create([...$data, 'status' => 'OPEN', 'created_by' => $request->user()->id]);

        return back()->with('status', 'Logged.');
    }

    public function link(Request $request, int $tender): RedirectResponse
    {
        $t = $this->workable($request, $tender, closedToo: true);
        $data = $request->validate(['opportunity_id' => ['nullable', 'integer']]);
        if (! empty($data['opportunity_id'])) {
            abort_unless(Opportunity::query()->visibleTo($request->user())->where('account_id', $t->account_id)->whereKey($data['opportunity_id'])->exists(), 404);
        }
        $t->update(['opportunity_id' => $data['opportunity_id'] ?? null]);

        return back()->with('status', $data['opportunity_id'] ? 'Linked to the opportunity.' : 'Unlinked.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, User $user, ?Tender $t = null): array
    {
        $data = $request->validate([
            'portal' => ['required', Lookup::rule(LookupList::TenderPortal)],
            'reference' => ['required', 'string', 'max:100', Rule::unique('tenders')->where(fn ($q) => $q->where('company', $user->company)->where('portal', $request->input('portal')))->ignore($t?->id)],
            'title' => ['required', 'string', 'max:200'],
            'account_id' => ['required', 'integer'],
            'item' => ['required', 'string', 'max:200'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'estimated_value' => ['required', 'numeric', 'min:1'],
            'principal_id' => ['nullable', 'integer', Rule::exists('principals', 'id')],
            'product' => ['nullable', Lookup::rule(LookupList::ProductCategory)],
            'owner_id' => ['nullable', 'integer'],
            ...collect(TenderRules::DATES)->mapWithKeys(fn ($l, $f) => [$f => ['nullable', 'date']])->all(),
        ], ['reference.unique' => 'This tender is captured already.', 'account_id.required' => 'Choose the buyer.']);
        abort_unless(Account::query()->visibleTo($user)->whereKey($data['account_id'])->exists(), 404);
        if (! empty($data['owner_id'])) {
            abort_unless($user->dataScope()->allowsOwner((int) $data['owner_id']) && User::whereKey($data['owner_id'])->where('company', $user->company)->whereIn('role', [Role::Exec, Role::Rm])->exists(), 422, 'Choose a Sales Exec or RM in your team.');
        } else {
            unset($data['owner_id']);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user): array
    {
        $scope = $user->dataScope();

        return [
            'portals' => Lookup::options(LookupList::TenderPortal),
            'products' => Lookup::options(LookupList::ProductCategory),
            'principals' => Principal::orderBy('name')->get(['id', 'name']),
            'owners' => User::where('company', $user->company)->whereIn('role', [Role::Exec, Role::Rm])
                ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('id', $scope->ownerIds))->orderBy('name')->limit(300)->get(['id', 'name']),
        ];
    }

    private function mayWork(User $user, Tender $t): bool
    {
        // the sales team works tenders; national roles outside it (Finance, Purchase, Warehouse...) only read them
        if (! in_array($user->role, [Role::Exec, Role::Rm, Role::Nsm, Role::Support, Role::Marketing], true)) {
            return false;
        }

        return $t->owner_id === $user->id || $user->dataScope()->allowsOwner($t->owner_id) || in_array($user->role, [Role::Support, Role::Marketing, Role::Nsm], true);
    }

    private function visible(Request $request, int $id): Tender
    {
        return Tender::query()->visibleTo($request->user())->findOrFail($id);
    }

    /** A tender the user may work on; once won, lost, no-go or cancelled only its opportunity link changes. */
    private function workable(Request $request, int $id, bool $closedToo = false): Tender
    {
        $t = $this->visible($request, $id);
        abort_unless($this->mayWork($request->user(), $t), 403);
        if (! $closedToo && ! TenderRules::isOpen($t->stage)) {
            abort(422, 'This tender is closed ('.TenderRules::label($t->stage).').');
        }

        return $t;
    }

    /**
     * @return array<string, string>
     */
    private function labels(LookupList $list): array
    {
        return array_column(Lookup::options($list), 'label', 'code');
    }
}
