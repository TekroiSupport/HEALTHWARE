<?php

namespace App\Http\Controllers;

use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadFlow;
use App\Domain\Leads\LeadStatus;
use App\Domain\Leads\LeadTransfer as LeadTransferRule;
use App\Domain\Lookups\LookupList;
use App\Domain\Territory\ClusterResolver;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Event;
use App\Models\Lead;
use App\Models\LeadHistory;
use App\Models\LeadTransfer;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\SapPartner;
use App\Models\User;
use App\Services\Leads;
use App\Services\Territory;
use App\Support\Like;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Leads and cold calls (docs/SPEC.md section 7.1; screens from the accepted prototype).
 * A Sales Exec sees the list; an RM or national role sees one card per cluster and
 * the assignment inbox, and opens a cluster's list.
 */
class LeadController extends Controller
{
    private const PAGE_SIZE = 40;

    private const FILTERS = ['all', 'unassigned', 'service', 'cold', 'mine', 'followups'];

    public function __construct(private readonly Leads $leads) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $clusterId = $request->integer('cluster') ?: null;
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'all';
        $search = trim((string) $request->query('q', ''));
        $labels = $this->labels();
        $managerView = LeadFlow::mayAssign($user->role) || $user->role->scope()->value === 'N';
        $base = Lead::query()->visibleTo($user);

        $counts = (clone $base)->toBase()->selectRaw(
            "SUM(CASE WHEN status NOT IN ('CONVERTED', 'CLOSED') THEN 1 ELSE 0 END) AS open_leads,
             COUNT(*) AS total,
             SUM(CASE WHEN owner_id IS NULL AND status = 'NEW' THEN 1 ELSE 0 END) AS unassigned,
             SUM(CASE WHEN source = 'SERVICE' THEN 1 ELSE 0 END) AS from_service"
        )->first();

        $shared = [
            'counts' => array_map('intval', (array) $counts),
            'labels' => $labels,
            'canCreate' => $user->role->maySell(),
            'queues' => [
                'unrouted' => self::mayRoute($user) ? (clone $base)->whereNull('cluster_id')->count() : 0,
                'transfers' => $user->role === Role::Rm ? LeadTransfer::where('status', LeadTransferRule::PENDING)->whereIn('to_region_id', $user->regions()->pluck('regions.id'))->count() : 0,
            ],
        ];

        if (in_array($request->query('queue'), ['unrouted', 'transfers'], true)) {
            return $this->queue($user, (string) $request->query('queue'), $shared);
        }

        if ($managerView && $clusterId === null && $filter === 'all' && $search === '' && $request->query('view') !== 'list') {
            return Inertia::render('Leads/Clusters', $shared + [
                'clusters' => $this->clusterSummary($user, $base),
                'inbox' => $this->inbox($user),
            ]);
        }

        $leads = (clone $base)
            ->with(['owner:id,name', 'account:id,name', 'cluster.region:id,name'])
            ->when($clusterId, fn (Builder $q) => $q->where('cluster_id', $clusterId))
            ->when($filter === 'unassigned', fn (Builder $q) => $q->whereNull('owner_id')->where('status', LeadStatus::New->value))
            ->when($filter === 'service', fn (Builder $q) => $q->where('source', 'SERVICE'))
            ->when($filter === 'cold', fn (Builder $q) => $q->where('status', LeadStatus::ColdCall->value))
            ->when($filter === 'mine', fn (Builder $q) => $q->where('owner_id', $user->id))
            ->when($filter === 'followups', fn (Builder $q) => $q->whereNotNull('follow_up_on')->where('follow_up_on', '<=', now()->toDateString())
                ->whereNotIn('status', [LeadStatus::Converted->value, LeadStatus::Closed->value]))
            ->when($search !== '', function (Builder $q) use ($search) {
                $mobile = MobileNumber::normalise($search);
                $mobile !== null
                    ? $q->where('mobile', $mobile)
                    : $q->where(fn ($q) => $q->where('contact_name', 'like', Like::contains($search))->orWhere('hospital_name', 'like', Like::contains($search)));
            })
            ->orderByDesc('created_at')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString()
            ->through(fn (Lead $l) => [
                'id' => $l->id,
                'name' => $l->contact_name,
                'who' => $labels['specialty'][$l->specialty] ?? $labels['role'][$l->contact_role] ?? null,
                'age' => $l->created_at->diffForHumans(short: true, syntax: CarbonInterface::DIFF_ABSOLUTE),
                'hospital' => $l->hospital(),
                'city' => $l->city,
                'source' => $labels['source'][$l->source] ?? $l->source,
                'interest' => $labels['product'][$l->product_interest] ?? $l->product_interest,
                'region' => $l->cluster?->region->name ?? 'Not routed',
                'cluster' => $l->cluster?->name ?? 'waiting for Sales Ops',
                'status' => $l->status->value,
                'statusLabel' => $l->status->label(),
                'owner' => $l->owner?->name,
                'followUp' => $l->follow_up_on?->format('d M'),
                'followUpDue' => $l->follow_up_on !== null && $l->follow_up_on->lte(today()) && $l->status->isOpen(),
            ]);

        return Inertia::render('Leads/Index', $shared + [
            'leads' => $leads,
            'filter' => $filter,
            'q' => $search,
            'cluster' => $clusterId ? Cluster::find($clusterId)?->only(['id', 'name']) : null,
            'managerView' => $managerView,
        ]);
    }

    public function create(Request $request): Response
    {
        $options = $this->options($request->user());
        // "+ Lead" from a Universe row (section 23.2): that hospital, even if it is not in the first 500
        $from = $request->integer('account_id') ?: null;
        $account = $from ? Account::query()->visibleTo($request->user())->find($from, ['id', 'name', 'city', 'pin', 'cluster_id']) : null;
        if ($account !== null && ! collect($options['accounts'])->contains('id', $account->id)) {
            $options['accounts'] = collect($options['accounts'])->prepend(['id' => $account->id, 'label' => "{$account->name} · {$account->city}", 'city' => $account->city, 'pin' => $account->pin, 'clusterId' => $account->cluster_id]);
        }

        return Inertia::render('Leads/Form', [
            'options' => $options,
            'duplicates' => $request->session()->get('duplicates', []),
            'accountId' => $account?->id,
        ]);
    }

    public function store(Request $request, Territory $territory): RedirectResponse
    {
        $user = $request->user();
        $data = $this->validated($request, $territory);

        $duplicates = [
            ...$this->leads->possibleDuplicates($user->company, $data['mobile'] ?? null, $data['email'] ?? null),
            ...$this->leads->hospitalMatches($user->company, $data['hospital_name'] ?? null, $data['city']),
        ];
        if ($duplicates !== [] && blank($request->input('duplicate_reason'))) {
            return back()->withInput()->with('duplicates', $duplicates);
        }

        $lead = $this->leads->create($user, $data + ['duplicate_reason' => $duplicates === [] ? null : $request->input('duplicate_reason')]);

        return redirect()->route('leads.show', $lead)->with('status', $lead->owner_id === $user->id
            ? 'Lead saved. It is yours.'
            : 'Lead saved. It waits for the Regional Manager to assign it.');
    }

    public function show(Request $request, int $lead): Response
    {
        $user = $request->user();
        $l = $this->visible($request, $lead)->load(['owner:id,name', 'account:id,name', 'cluster.region:id,name', 'history.by:id,name', 'history.toOwner:id,name']);
        $labels = $this->labels();
        $mayWork = $this->mayWork($user, $l);

        return Inertia::render('Leads/Show', [
            'activities' => ActivityController::panel($request->user(), 'lead_id', $l->id),
            'lead' => [
                'id' => $l->id,
                'name' => $l->contact_name,
                'mobile' => MobileNumber::display($l->mobile),
                'email' => $l->email,
                'who' => $labels['specialty'][$l->specialty] ?? $labels['role'][$l->contact_role] ?? null,
                'hospital' => $l->hospital(),
                'accountId' => $l->account_id,
                'city' => $l->city,
                'pin' => $l->pin,
                'region' => $l->cluster?->region->name ?? 'Not routed',
                'cluster' => $l->cluster?->name ?? 'waiting for Sales Ops',
                'interest' => $labels['product'][$l->product_interest] ?? $l->product_interest,
                'source' => $labels['source'][$l->source] ?? $l->source,
                // the dealer that passed the lead on (section 12)
                'referredBy' => $l->referred_by_dealer === null ? null : (SapPartner::whereKey($l->referred_by_dealer)->value('name') ?? $l->referred_by_dealer),
                'requirement' => $l->requirement,
                'remarks' => $l->remarks,
                'status' => $l->status->value,
                'statusLabel' => $l->status->label(),
                'owner' => $l->owner?->name,
                'ownerId' => $l->owner_id,
                'followUp' => $l->follow_up_on?->format('d M Y'),
                'coldCallReason' => $labels['cold'][$l->cold_call_reason] ?? null,
                'closureReason' => $labels['closure'][$l->closure_reason] ?? null,
                'profileComplete' => $l->profileComplete(),
                'opportunityId' => $l->opportunity_id,
                'history' => $l->history->sortByDesc('id')->values()->map(fn (LeadHistory $h) => [
                    'at' => $h->created_at->format('d M Y, H:i'),
                    'by' => $h->by?->name ?? 'System',
                    'text' => $this->describe($h, $labels),
                    'remarks' => $h->remarks,
                ]),
            ],
            'moves' => $mayWork ? array_map(fn (LeadStatus $s) => ['value' => $s->value, 'label' => $s->label()], LeadFlow::choices($l->status, $user->role)) : [],
            'assignees' => LeadFlow::mayAssign($user->role) && $l->status->isOpen() ? $this->assigneeOptions($user, $l) : [],
            'options' => [
                'communication' => Lookup::options(LookupList::CommunicationType),
                'coldReasons' => Lookup::options(LookupList::ColdCallReason),
                'closureReasons' => Lookup::options(LookupList::ClosureReason),
            ],
            'canEditProfile' => $mayWork && $l->status->isOpen(),
            'profileOptions' => [
                'specialties' => Lookup::options(LookupList::Specialty),
                'roles' => Lookup::options(LookupList::ContactRole),
                'products' => Lookup::options(LookupList::ProductCategory),
            ],
            'profile' => $l->only(['specialty', 'contact_role', 'hospital_name', 'product_interest', 'requirement', 'email']),
            'event' => $l->event_id ? Event::whereKey($l->event_id)->first(['id', 'name'])?->only(['id', 'name']) : null,
            'transfer' => $this->pendingTransfer($l),
            'transferRegions' => $user->role === Role::Rm && $l->status->isOpen()
                ? Region::where('company', $user->company)->whereNotIn('id', $user->regions()->pluck('regions.id'))->orderBy('name')->get(['id', 'name'])
                : [],
            'routeClusters' => $l->cluster_id === null && self::mayRoute($user) ? $this->options($user)['clusters'] : [],
        ]);
    }

    public function requestTransfer(Request $request, int $lead): RedirectResponse
    {
        $l = $this->visible($request, $lead);
        $data = $request->validate([
            'to_region_id' => ['required', 'integer', Rule::exists('regions', 'id')->where('company', $request->user()->company)],
            'reason' => ['required', 'string', 'max:250'],
        ], ['to_region_id.required' => 'Choose the region.', 'reason.required' => 'Say why the lead belongs to that region.']);
        $this->leads->requestTransfer($request->user(), $l, Region::findOrFail($data['to_region_id']), $data['reason']);

        return back()->with('status', 'Sent to the Regional Manager of that region to approve.');
    }

    public function decideTransfer(Request $request, int $transfer): RedirectResponse
    {
        $t = LeadTransfer::whereKey($transfer)->whereHas('lead', fn ($q) => $q->where('company', $request->user()->company))->firstOrFail();
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'owner_id' => ['nullable', 'integer'],
            'remarks' => ['nullable', 'string', 'max:250'],
        ]);
        $approve = $data['action'] === 'approve';
        $this->leads->decideTransfer($request->user(), $t, $approve, $approve && isset($data['owner_id']) ? User::find($data['owner_id']) : null, $data['remarks'] ?? null);

        return back()->with('status', $approve ? 'Lead taken and assigned.' : 'Transfer refused. The other Regional Manager has been told.');
    }

    public function route(Request $request, int $lead): RedirectResponse
    {
        abort_unless(self::mayRoute($request->user()), 403);
        $l = $this->visible($request, $lead);
        $data = $request->validate(['cluster_id' => ['required', 'integer']], ['cluster_id.required' => 'Choose the cluster.']);
        $cluster = Cluster::whereKey($data['cluster_id'])->whereHas('region', fn ($q) => $q->where('company', $request->user()->company))->firstOrFail();
        $this->leads->route($request->user(), $l, $cluster);

        return back()->with('status', "Routed to {$cluster->name}. Its Regional Manager can assign it now.");
    }

    /**
     * @return array{id: int, region: string, reason: string, by: string|null}|null
     */
    private function pendingTransfer(Lead $l): ?array
    {
        $t = LeadTransfer::where('lead_id', $l->id)->where('status', LeadTransferRule::PENDING)->with('toRegion:id,name', 'requester:id,name')->first();

        return $t === null ? null : ['id' => $t->id, 'region' => $t->toRegion->name, 'reason' => $t->reason, 'by' => $t->requester?->name];
    }

    /**
     * Sales Ops (Sales Support), Marketing and the NSM route leads whose PIN or city is in no cluster.
     */
    public static function mayRoute(User $user): bool
    {
        return in_array($user->role, [Role::Support, Role::Marketing, Role::Nsm], true);
    }

    /**
     * The Sales Ops queue (leads in no cluster) or the transfers waiting for this RM.
     *
     * @param  array<string, mixed>  $shared
     */
    private function queue(User $user, string $queue, array $shared): Response
    {
        if ($queue === 'unrouted') {
            abort_unless(self::mayRoute($user), 403);
            $rows = Lead::query()->visibleTo($user)->whereNull('cluster_id')->with('event:id,name')->orderBy('created_at')->limit(300)->get()
                ->map(fn (Lead $l) => ['id' => $l->id, 'name' => $l->contact_name, 'hospital' => $l->hospital(), 'city' => $l->city, 'pin' => $l->pin,
                    'event' => $l->event?->name, 'age' => $l->created_at->diffForHumans()]);
        } else {
            abort_unless($user->role === Role::Rm, 403);
            $rows = LeadTransfer::where('status', LeadTransferRule::PENDING)->whereIn('to_region_id', $user->regions()->pluck('regions.id'))
                ->with(['lead.cluster.region:id,name', 'lead.owner:id,name', 'requester:id,name', 'toRegion:id,name'])->orderBy('created_at')->limit(200)->get()
                ->map(fn (LeadTransfer $t) => ['id' => $t->id, 'leadId' => $t->lead_id, 'name' => $t->lead->contact_name, 'hospital' => $t->lead->hospital(),
                    'city' => $t->lead->city, 'from' => $t->lead->cluster?->region->name, 'to' => $t->toRegion->name, 'by' => $t->requester?->name,
                    'reason' => $t->reason, 'owner' => $t->lead->owner?->name, 'age' => $t->created_at->diffForHumans()]);
        }

        return Inertia::render('Leads/Queue', $shared + [
            'queue' => $queue,
            'rows' => $rows,
            'clusters' => $queue === 'unrouted' ? $this->options($user)['clusters'] : [],
            'assignees' => $queue === 'transfers' ? $this->leads->assignees($user)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values() : [],
        ]);
    }

    public function move(Request $request, int $lead): RedirectResponse
    {
        $l = $this->visible($request, $lead);
        abort_unless($this->mayWork($request->user(), $l), 403, 'Only the lead\'s owner or their manager can change it.');

        $data = $request->validate([
            'status' => ['required', Rule::enum(LeadStatus::class)],
            'communication_type' => ['nullable', Lookup::rule(LookupList::CommunicationType)],
            'cold_call_reason' => ['nullable', Lookup::rule(LookupList::ColdCallReason)],
            'closure_reason' => ['nullable', Lookup::rule(LookupList::ClosureReason)],
            'follow_up_on' => ['nullable', 'date_format:Y-m-d'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $to = LeadStatus::from($data['status']);
        $this->leads->move($request->user(), $l, $to, $data);

        return back()->with('status', 'Lead is now '.$l->fresh()->status->label().'.');
    }

    public function assign(Request $request, int $lead): RedirectResponse
    {
        $l = $this->visible($request, $lead);
        $data = $request->validate([
            'owner_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:250'],
        ]);
        $to = User::find($data['owner_id']) ?? throw ValidationException::withMessages(['owner_id' => 'Choose a Sales Exec in your team.']);

        $this->leads->assign($request->user(), $l, $to, $data['reason'] ?? null);

        return back()->with('status', "Lead assigned to {$to->name}.");
    }

    /**
     * Profile fields (section 7.1, step 5). Region and Cluster are not changed here.
     */
    public function updateProfile(Request $request, int $lead): RedirectResponse
    {
        $l = $this->visible($request, $lead);
        abort_unless($this->mayWork($request->user(), $l) && $l->status->isOpen(), 403);

        $data = $request->validate([
            'specialty' => ['nullable', 'required_without:contact_role', Lookup::rule(LookupList::Specialty)],
            'contact_role' => ['nullable', 'required_without:specialty', Lookup::rule(LookupList::ContactRole)],
            'hospital_name' => [$l->account_id === null ? 'required' : 'nullable', 'string', 'max:150'],
            'product_interest' => ['required', Lookup::rule(LookupList::ProductCategory)],
            'requirement' => ['nullable', 'string', 'max:2000'],
            'email' => ['nullable', 'email', 'max:120'],
        ], ['specialty.required_without' => 'Choose the specialty, or the role for a non-clinician.']);

        $l->update($data);

        return back()->with('status', 'Profile saved.');
    }

    /**
     * The owner works the lead; their RM or the NSM may too.
     */
    private function mayWork(User $user, Lead $lead): bool
    {
        return $user->role->maySell() && ($lead->owner_id === $user->id || LeadFlow::mayAssign($user->role));
    }

    private function visible(Request $request, int $id): Lead
    {
        return Lead::query()->visibleTo($request->user())->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Territory $territory): array
    {
        if (blank($request->input('cluster_id'))) {
            $found = $territory->resolver()->resolve($request->input('pin'), $request->input('city'));
            $request->merge(['cluster_id' => $found['cluster']]);
        }

        $user = $request->user();
        $data = $request->validate([
            'contact_name' => ['required', 'string', 'max:120'],
            'mobile' => ['nullable', 'required_without:email', 'string', function ($attr, $value, $fail) {
                if (MobileNumber::normalise($value) === null) {
                    $fail('Give an Indian mobile number: ten digits starting 6 to 9.');
                }
            }],
            'email' => ['nullable', 'required_without:mobile', 'email', 'max:120'],
            'specialty' => ['nullable', 'required_without:contact_role', Lookup::rule(LookupList::Specialty)],
            'contact_role' => ['nullable', 'required_without:specialty', Lookup::rule(LookupList::ContactRole)],
            'account_id' => ['nullable', 'integer', function ($attr, $value, $fail) use ($user) {
                if (! Account::query()->visibleTo($user)->whereKey($value)->exists()) {
                    $fail('Choose a hospital from your accounts, or type its name.');
                }
            }],
            'hospital_name' => ['nullable', 'required_without:account_id', 'string', 'max:150'],
            'city' => ['required', 'string', 'max:80'],
            'pin' => ['nullable', 'string', function ($attr, $value, $fail) {
                if (ClusterResolver::normalisePin($value) === null) {
                    $fail('A PIN code is six digits, not starting with 0.');
                }
            }],
            'cluster_id' => ['required', 'integer', function ($attr, $value, $fail) use ($user) {
                if (! Cluster::whereKey($value)->whereHas('region', fn ($q) => $q->where('company', $user->company))->exists()) {
                    $fail('Choose the cluster.');
                }
            }],
            'product_interest' => ['required', Lookup::rule(LookupList::ProductCategory)],
            'source' => ['required', Lookup::rule(LookupList::LeadSource)],
            'requirement' => ['nullable', 'string', 'max:2000'],
            'event_id' => ['nullable', 'integer', Rule::exists('events', 'id')->where('company', $user->company)],
            'remarks' => [Rule::requiredIf($request->input('source') === LookupList::OTHER), 'nullable', 'string', 'max:2000'],
        ], [
            'mobile.required_without' => 'Give a mobile number or an email.',
            'email.required_without' => 'Give a mobile number or an email.',
            'specialty.required_without' => 'Choose the specialty, or the role for a non-clinician.',
            'contact_role.required_without' => 'Choose the specialty, or the role for a non-clinician.',
            'hospital_name.required_without' => 'Choose the hospital or type its name.',
            'cluster_id.required' => 'The PIN code is not in the territory list yet: choose the cluster.',
        ]);

        $data['mobile'] = MobileNumber::normalise($data['mobile'] ?? null);
        $data['pin'] = ClusterResolver::normalisePin($data['pin'] ?? null);
        $data['cluster_id'] = (int) $data['cluster_id'];
        if (filled($data['account_id'] ?? null)) {
            $data['hospital_name'] = null;
        }

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function clusterSummary(User $user, Builder $base): array
    {
        $rows = (clone $base)->toBase()
            ->groupBy('cluster_id')
            ->selectRaw("cluster_id, COUNT(*) AS leads, SUM(CASE WHEN owner_id IS NULL AND status = 'NEW' THEN 1 ELSE 0 END) AS unassigned")
            ->get()->keyBy('cluster_id');
        $clusterIds = $user->territoryClusterIds();
        $execs = User::where('role', 'EXEC')->where('company', $user->company)->with('clusters:id')->get(['id', 'name']);

        return Cluster::with('region:id,name')
            ->whereHas('region', fn ($q) => $q->where('company', $user->company))
            ->when($clusterIds !== null, fn ($q) => $q->whereIn('id', $clusterIds))
            ->get()
            ->map(fn (Cluster $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'region' => $c->region->name,
                'execs' => $execs->filter(fn ($u) => $u->clusters->contains('id', $c->id))->pluck('name')->values(),
                'leads' => (int) ($rows[$c->id]->leads ?? 0),
                'unassigned' => (int) ($rows[$c->id]->unassigned ?? 0),
            ])
            ->sortByDesc('leads')->values()->all();
    }

    /**
     * Unassigned leads the user may assign, each with the Execs who cover its cluster suggested first.
     *
     * @return list<array<string, mixed>>
     */
    private function inbox(User $user): array
    {
        if (! LeadFlow::mayAssign($user->role)) {
            return [];
        }
        $labels = $this->labels();

        return Lead::query()->visibleTo($user)
            ->whereNull('owner_id')->where('status', LeadStatus::New->value)
            ->with(['account:id,name', 'cluster:id,name'])
            ->orderBy('created_at')
            ->limit(50)
            ->get()
            ->map(fn (Lead $l) => [
                'id' => $l->id,
                'name' => $l->contact_name,
                'source' => $labels['source'][$l->source] ?? $l->source,
                'hospital' => $l->hospital(),
                'interest' => $labels['product'][$l->product_interest] ?? $l->product_interest,
                'city' => $l->city,
                'age' => $l->created_at->diffForHumans(),
                'assignees' => $this->assigneeOptions($user, $l),
            ])->all();
    }

    /**
     * @return list<array{id: int, label: string, covers: bool}>
     */
    private function assigneeOptions(User $user, Lead $lead): array
    {
        return $this->leads->assignees($user)
            ->map(fn (User $u) => [
                'id' => $u->id,
                'covers' => $u->clusters->contains('id', $lead->cluster_id),
                'label' => $u->name.($u->clusters->isEmpty() ? '' : ' · covers '.$u->clusters->pluck('name')->join(', ')),
            ])
            ->sortByDesc('covers')->values()->all();
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     */
    private function describe(LeadHistory $h, array $labels): string
    {
        $status = fn (?string $s) => $s === null ? '' : LeadStatus::from($s)->label();
        $d = $h->details ?? [];

        return match ($h->kind) {
            'created' => 'Lead created ('.($labels['source'][$d['source'] ?? ''] ?? 'no source').')'.($h->to_owner_id ? '' : ', waiting to be assigned'),
            'assigned' => 'Assigned to '.($h->toOwner?->name ?? '—'),
            'transfer' => 'Transfer to another region',
            'routed' => 'Routed by Sales Ops',
            default => $status($h->from_status).' → '.$status($h->to_status)
                .(isset($d['communication_type']) ? ' · '.($labels['communication'][$d['communication_type']] ?? $d['communication_type']) : '')
                .(isset($d['cold_call_reason']) ? ' · '.($labels['cold'][$d['cold_call_reason']] ?? $d['cold_call_reason']) : '')
                .(isset($d['closure_reason']) ? ' · '.($labels['closure'][$d['closure_reason']] ?? $d['closure_reason']) : '')
                .(isset($d['follow_up_on']) ? ' · follow up '.date('d M Y', strtotime($d['follow_up_on'])) : ''),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function options(User $user): array
    {
        return [
            'specialties' => Lookup::options(LookupList::Specialty),
            'roles' => Lookup::options(LookupList::ContactRole),
            'products' => Lookup::options(LookupList::ProductCategory),
            'sources' => Lookup::options(LookupList::LeadSource),
            // an event must exist before leads are tagged to it (section 7.2): recent and coming ones
            'events' => Event::ofCompany($user->company)->whereBetween('starts_on', [now()->subDays(120)->toDateString(), now()->addDays(60)->toDateString()])
                ->orderByDesc('starts_on')->limit(100)->get()->map(fn (Event $e) => ['id' => $e->id, 'label' => "{$e->name} · {$e->city} · {$e->dates()}", 'type' => $e->type]),
            'accounts' => Account::query()->visibleTo($user)->orderBy('name')->limit(500)->get(['id', 'name', 'city', 'pin', 'cluster_id'])
                ->map(fn (Account $a) => ['id' => $a->id, 'label' => "{$a->name} · {$a->city}", 'city' => $a->city, 'pin' => $a->pin, 'clusterId' => $a->cluster_id]),
            'clusters' => Cluster::with('region:id,name')
                ->whereHas('region', fn ($q) => $q->where('company', $user->company))
                ->get()->sortBy(fn (Cluster $c) => $c->region->name.' '.$c->name)->values()
                ->map(fn (Cluster $c) => ['id' => $c->id, 'label' => $c->region->name.' · '.$c->name]),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function labels(): array
    {
        $map = fn (LookupList $l) => array_column(Lookup::options($l), 'label', 'code');

        return [
            'specialty' => $map(LookupList::Specialty),
            'role' => $map(LookupList::ContactRole),
            'product' => $map(LookupList::ProductCategory),
            'source' => $map(LookupList::LeadSource),
            'communication' => $map(LookupList::CommunicationType),
            'cold' => $map(LookupList::ColdCallReason),
            'closure' => $map(LookupList::ClosureReason),
        ];
    }
}
