<?php

namespace App\Http\Controllers;

use App\Domain\Demos\DemoAvailability;
use App\Domain\Demos\DemoFlow;
use App\Domain\Identity\Role;
use App\Models\Demo;
use App\Models\DemoEvent;
use App\Models\DemoLine;
use App\Models\DemoUnit;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\SapItem;
use App\Models\User;
use App\Services\Demos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Demo bookings and demo units (docs/SPEC.md section 11).
 */
class DemoController extends Controller
{
    private const FILTERS = ['all', 'waiting', 'booked', 'out', 'done'];

    public function __construct(private readonly Demos $demos) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $tab = $request->query('tab') === 'units' ? 'units' : 'bookings';
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'all';
        $visible = fn () => Demo::query()->visibleTo($user);

        $bookings = $visible()
            ->when($filter === 'waiting', fn (Builder $q) => $q->where(fn ($q) => $q->where('status', DemoFlow::REQUESTED)->orWhereNotNull('extension_to')))
            ->when($filter === 'booked', fn (Builder $q) => $q->whereIn('status', [DemoFlow::PCPNDT_PENDING, DemoFlow::APPROVED]))
            ->when($filter === 'out', fn (Builder $q) => $q->whereIn('status', [DemoFlow::DISPATCHED, DemoFlow::AT_SITE]))
            ->when($filter === 'done', fn (Builder $q) => $q->whereIn('status', [DemoFlow::RETURNED, DemoFlow::FEEDBACK_DONE, DemoFlow::CLOSED, DemoFlow::REJECTED, DemoFlow::CANCELLED]))
            ->with(['unit:id,serial,model', 'account:id,name', 'requester:id,name', 'engineer:id,name'])
            ->orderByRaw('CASE WHEN extension_to IS NOT NULL OR status = ? THEN 0 ELSE 1 END', [DemoFlow::REQUESTED])
            ->orderByDesc('starts_on')
            ->paginate(25)->withQueryString()
            ->through(fn (Demo $d) => self::row($d));

        $count = fn (array $statuses) => $visible()->whereIn('status', $statuses)->count();

        return Inertia::render('Demos/Index', [
            'tab' => $tab,
            'filter' => $filter,
            'bookings' => $bookings,
            'kpis' => [
                'waiting' => $visible()->where(fn ($q) => $q->where('status', DemoFlow::REQUESTED)->orWhereNotNull('extension_to'))->count(),
                'booked' => $count([DemoFlow::PCPNDT_PENDING, DemoFlow::APPROVED]),
                'out' => $count([DemoFlow::DISPATCHED, DemoFlow::AT_SITE]),
            ],
            'units' => $tab === 'units' ? $this->units($user) : [],
            'isApprover' => $user->hasRole(Role::DemoApprover),
        ]);
    }

    public function show(Request $request, int $demo): Response
    {
        $user = $request->user();
        $d = $this->visible($request, $demo)->load([
            'unit.region:id,name', 'account:id,name,city', 'requester:id,name', 'engineer:id,name',
            'opportunity:id,title,owner_id,principal_id', 'lines', 'events.by:id,name',
        ]);
        $roles = $this->demos->roles($user);
        $side = $this->requesterSide($user, $d);
        $may = fn (string $action) => DemoFlow::mayAct($action, $roles, $side) && DemoFlow::next($d->status, $action, $d->unit->is_ultrasound) !== null;
        $canApprove = $may('approve');

        return Inertia::render('Demos/Show', [
            'demo' => [
                ...self::row($d),
                'opportunity' => ['id' => $d->opportunity->id, 'title' => $d->opportunity->title],
                'accountId' => $d->account_id,
                'site' => $d->site,
                'reason' => $d->reason,
                'bookedEndsOn' => $d->booked_ends_on->format('j M Y'),
                'extended' => ! $d->ends_on->equalTo($d->booked_ends_on),
                'extensionTo' => $d->extension_to?->format('j M Y'),
                'extensionReason' => $d->extension_reason,
                'endsOn' => $d->ends_on->toDateString(),
                'approvedAt' => $d->approved_at?->format('j M Y, H:i'),
                'lines' => $d->lines->map(fn (DemoLine $l) => ['itemCode' => $l->item_code, 'description' => $l->description, 'quantity' => (float) $l->quantity]),
                'history' => $d->events->sortByDesc('id')->values()->map(fn (DemoEvent $e) => [
                    'at' => $e->created_at->format('j M Y, H:i'),
                    'by' => $e->by?->name ?? 'System',
                    'action' => ucfirst($e->action),
                    'remarks' => $e->remarks,
                ]),
            ],
            'unit' => $this->unitRow($d->unit),
            'can' => [
                'approve' => $canApprove,
                'reject' => $may('reject'),
                'cancel' => $may('cancel'),
                'extend' => $may('extend') && $d->extension_to === null,
                'decideExtension' => $may('decide_extension') && $d->extension_to !== null,
            ],
            'engineers' => $canApprove ? $this->demos->engineers($d->company)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values() : [],
            'items' => $canApprove ? $this->items($d->unit->principal_id ?? $d->opportunity->principal_id) : [],
        ]);
    }

    /**
     * The request form, from an opportunity.
     */
    public function create(Request $request, int $opportunity): Response
    {
        $o = $this->workable($request, $opportunity)->load('account:id,name,city', 'principal:id,name');
        $today = now()->toDateString();

        $units = DemoUnit::where('company', $o->company)->where('active', true)
            ->with('principal:id,name')
            ->orderByRaw('CASE WHEN principal_id = ? THEN 0 ELSE 1 END', [$o->principal_id])
            ->orderBy('model')->orderBy('serial')->limit(200)->get()
            ->map(function (DemoUnit $u) use ($today) {
                $bookings = $u->bookings();

                return [
                    ...$this->unitRow($u, $bookings),
                    'earliest' => DemoAvailability::earliestStart($u->is_ultrasound, $today),
                    'itemCode' => $u->item_code,
                    'blocks' => array_values(array_map(fn ($b) => [
                        'from' => $b['starts_on'], 'to' => DemoAvailability::blockedUntil($b), 'end' => $b['ends_on'],
                        'no' => $b['no'], 'holder' => $b['holder'], 'location' => $b['location'],
                    ], array_filter($bookings, fn ($b) => DemoAvailability::blockedUntil($b) >= $today))),
                ];
            });

        return Inertia::render('Demos/Create', [
            'opportunity' => ['id' => $o->id, 'title' => $o->title, 'account' => $o->account->name, 'principal' => $o->principal->name, 'site' => trim($o->account->name.', '.$o->account->city, ', ')],
            'units' => $units,
            'items' => $this->items($o->principal_id),
            'today' => $today,
        ]);
    }

    public function store(Request $request, int $opportunity): RedirectResponse
    {
        $o = $this->workable($request, $opportunity);
        abort_unless($o->stage->isOpen(), 403);
        $data = $request->validate([
            'unit_id' => ['required', 'integer', Rule::exists('demo_units', 'id')->where('company', $o->company)->where('active', true)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d'],
            'site' => ['required', 'string', 'max:250'],
            'reason' => ['required', 'string', 'max:2000'],
            ...$this->lineRules(),
        ], [
            'unit_id.required' => 'Choose the demo unit.',
            'reason.required' => 'Say why the customer needs the demo.',
            'site.required' => 'Say where the demo will be.',
        ]);

        $demo = $this->demos->request($request->user(), $o, $data, $this->lines($data['lines'] ?? []));

        return redirect()->route('demos.show', $demo)->with('status', "Demo {$demo->demo_no} requested. The Demo Approver has been told.");
    }

    public function approve(Request $request, int $demo): RedirectResponse
    {
        $d = $this->visible($request, $demo);
        $data = $request->validate([
            'cae_id' => ['required', 'integer'],
            'change_lines' => ['boolean'],
            ...$this->lineRules(),
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], ['cae_id.required' => 'Choose a Clinical Apps Engineer.']);

        $this->demos->approve($request->user(), $d, (int) $data['cae_id'], ($data['change_lines'] ?? false) ? $this->lines($data['lines'] ?? []) : null, $data['remarks'] ?? null);

        return back()->with('status', 'Approved. The requester, the engineer and Warehouse have been told.');
    }

    public function reject(Request $request, int $demo): RedirectResponse
    {
        $d = $this->visible($request, $demo);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Say why it is not approved.']);
        $this->demos->reject($request->user(), $d, $data['reason']);

        return back()->with('status', 'Not approved. The requester has been told.');
    }

    public function cancel(Request $request, int $demo): RedirectResponse
    {
        $d = $this->visible($request, $demo);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Say why it is cancelled.']);
        $this->demos->cancel($request->user(), $d, $data['reason'], $this->requesterSide($request->user(), $d));

        return back()->with('status', 'Cancelled. The unit is free for those dates again.');
    }

    public function extend(Request $request, int $demo): RedirectResponse
    {
        $d = $this->visible($request, $demo);
        abort_unless(DemoFlow::mayAct('extend', $this->demos->roles($request->user()), $this->requesterSide($request->user(), $d)), 403);
        $data = $request->validate(['ends_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:1000']],
            ['reason.required' => 'Say why more days are needed.']);
        $this->demos->requestExtension($request->user(), $d, $data['ends_on'], $data['reason']);

        return back()->with('status', 'Extension asked for. The Demo Approver has been told.');
    }

    public function decideExtension(Request $request, int $demo): RedirectResponse
    {
        $d = $this->visible($request, $demo);
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'reject'])], 'remarks' => ['nullable', 'string', 'max:1000', 'required_if:action,reject']],
            ['remarks.required_if' => 'Say why the extension is not approved.']);
        $this->demos->decideExtension($request->user(), $d, $data['action'] === 'approve', $data['remarks'] ?? null);

        return back()->with('status', $data['action'] === 'approve' ? 'Extended.' : 'Extension not approved.');
    }

    /**
     * Demos of one opportunity, for its page.
     *
     * @return list<array<string, mixed>>
     */
    public static function forOpportunity(User $user, int $opportunityId): array
    {
        return Demo::query()->visibleTo($user)->where('opportunity_id', $opportunityId)
            ->with(['unit:id,serial,model', 'account:id,name', 'requester:id,name', 'engineer:id,name'])
            ->orderByDesc('starts_on')->limit(20)->get()
            ->map(fn (Demo $d) => self::row($d))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(Demo $d): array
    {
        return [
            'id' => $d->id,
            'no' => $d->demo_no,
            'unit' => $d->unit->model.' · '.$d->unit->serial,
            'account' => $d->account->name,
            'requester' => $d->requester->name,
            'engineer' => $d->engineer?->name,
            'dates' => $d->starts_on->format('j M').' – '.$d->ends_on->format('j M Y'),
            'days' => DemoAvailability::days($d->starts_on->toDateString(), $d->ends_on->toDateString()),
            'status' => $d->status,
            'statusLabel' => $d->statusLabel(),
            'waiting' => $d->waitsForApprover(),
            'extensionPending' => $d->extension_to !== null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function units(User $user): array
    {
        return DemoUnit::where('company', $user->company)->with('region:id,name')
            ->orderByDesc('active')->orderBy('model')->orderBy('serial')->limit(200)->get()
            ->map(fn (DemoUnit $u) => $this->unitRow($u))->all();
    }

    /**
     * @param  list<array<string, mixed>>|null  $bookings
     * @return array<string, mixed>
     */
    private function unitRow(DemoUnit $u, ?array $bookings = null): array
    {
        $state = $u->state($bookings);

        return [
            'id' => $u->id,
            'serial' => $u->serial,
            'model' => $u->model,
            'ultrasound' => $u->is_ultrasound,
            'region' => $u->region?->name,
            'location' => $u->location,
            'state' => $state['code'],
            'stateLabel' => $state['label'],
            'holder' => $state['holder'],
            'demoId' => $state['demoId'],
            'nextFree' => date('j M Y', strtotime($state['nextFree'])),
            'bookedFrom' => $state['bookedFrom'] ? date('j M', strtotime($state['bookedFrom'])) : null,
            'overdue' => $state['overdue'],
        ];
    }

    /**
     * Items that can go on a demo BOM: the principal's items.
     *
     * @return list<array{code: string, name: string}>
     */
    private function items(?int $principalId): array
    {
        $code = Principal::whereKey($principalId)->value('code');

        return SapItem::where('active', true)->when($code, fn ($q) => $q->where('principal_code', $code))
            ->orderBy('name')->limit(300)->get(['item_code', 'name'])
            ->map(fn (SapItem $i) => ['code' => $i->item_code, 'name' => $i->name])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function lineRules(): array
    {
        return [
            'lines' => ['array', 'max:30'],
            'lines.*.item_code' => ['required', 'string', Rule::exists('sap_items', 'item_code')->where('active', true)],
            'lines.*.quantity' => ['required', 'numeric', 'min:1', 'max:999'],
        ];
    }

    /**
     * Description comes from the item master, never typed.
     *
     * @param  list<array{item_code: string, quantity: mixed}>  $in
     * @return list<array{item_code: string, description: string, quantity: float}>
     */
    private function lines(array $in): array
    {
        $names = SapItem::whereIn('item_code', array_column($in, 'item_code'))->pluck('name', 'item_code');

        return array_map(fn ($l) => ['item_code' => $l['item_code'], 'description' => (string) $names[$l['item_code']], 'quantity' => (float) $l['quantity']], $in);
    }

    /**
     * The requester, the opportunity's owner, or their RM / the NSM.
     */
    private function requesterSide(User $user, Demo $d): bool
    {
        if (! $user->role->maySell()) {
            return false;
        }
        $owner = $d->opportunity()->value('owner_id');

        return $d->requested_by === $user->id || $owner === $user->id
            || (in_array($user->role, [Role::Rm, Role::Nsm], true) && ($user->dataScope()->allowsOwner($d->requested_by) || $user->dataScope()->allowsOwner($owner)));
    }

    private function visible(Request $request, int $id): Demo
    {
        return Demo::query()->visibleTo($request->user())->findOrFail($id);
    }

    /**
     * An opportunity the user may request a demo for: its owner, or an RM / the NSM who sees it.
     */
    private function workable(Request $request, int $id): Opportunity
    {
        $user = $request->user();
        $o = Opportunity::query()->visibleTo($user)->findOrFail($id);
        abort_unless($user->role->maySell() && ($o->owner_id === $user->id || in_array($user->role, [Role::Rm, Role::Nsm], true)), 403);

        return $o;
    }
}
