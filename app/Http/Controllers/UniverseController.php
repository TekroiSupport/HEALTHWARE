<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Universe\DefaultFitRules;
use App\Domain\Universe\FitScore;
use App\Models\Account;
use App\Models\AccountFitScore;
use App\Models\AccountInstall;
use App\Models\Doctor;
use App\Models\FitRule;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\UniverseSegment;
use App\Models\User;
use App\Services\FitScores;
use App\Services\Steward;
use App\Services\UniverseQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Universe, the market master (docs/SPEC.md section 23.2; prototype "Universe"): every hospital
 * in the user's scope, customer or prospect, filtered and sorted by fit for a principal; each
 * hospital's market profile; saved segments; and the fit rules Admin sets.
 */
class UniverseController extends Controller
{
    private const PAGE = 50;

    public function __construct(private readonly UniverseQuery $universe, private readonly FitScores $fits) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $principals = Principal::orderBy('name')->get(['id', 'name', 'code']);
        $principal = $principals->firstWhere('id', $request->integer('principal')) ?? $principals->firstWhere('code', 'BK') ?? $principals->first();
        $rule = $principal ? FitRule::current($principal->id) : null;
        $bands = $rule ? ['prospect_at' => $rule->prospect_at, 'watch_at' => $rule->watch_at] : null;
        $filters = UniverseQuery::clean($request->query());
        $search = trim((string) $request->query('q', ''));

        $page = $this->universe->query($user, $filters, $principal?->id, $search, $bands)
            ->with(['cluster:id,name', 'procedures:id,account_id,procedure,per_month'])
            ->paginate(self::PAGE)->withQueryString();
        $labels = $this->labels();
        $others = AccountFitScore::whereIn('account_id', collect($page->items())->pluck('id'))->where('account_fit_scores.principal_id', '!=', $principal?->id ?? 0)
            ->join('fit_rules', 'fit_rules.id', '=', 'account_fit_scores.fit_rule_id')
            ->whereColumn('account_fit_scores.score', '>=', 'fit_rules.prospect_at')
            ->get(['account_fit_scores.account_id', 'account_fit_scores.principal_id'])->groupBy('account_id');

        return Inertia::render('Universe/Index', [
            'steward' => Steward::may($user),
            'counts' => [
                'hospitals' => Account::query()->visibleTo($user)->count(),
                'doctors' => Doctor::query()->visibleTo($user)->count(),
                'matching' => $page->total(),
            ],
            'groups' => UniverseQuery::groups(),
            'filters' => $filters,
            'search' => $search,
            'principals' => $principals->map(fn ($p) => ['id' => $p->id, 'name' => $p->name]),
            'principal' => $principal ? ['id' => $principal->id, 'name' => $principal->name] : null,
            'rule' => $rule ? $this->ruleView($rule) : null,
            'rows' => collect($page->items())->map(fn (Account $a) => $this->row($a, $labels, $rule, ($others[$a->id] ?? collect())->map(fn ($o) => $principals->firstWhere('id', $o->principal_id)?->name)->filter()->values()->all())),
            'pages' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'segments' => UniverseSegment::where('user_id', $user->id)->latest()->limit(20)->get(['id', 'name', 'filters', 'principal_id']),
            'canEditRules' => $user->role === Role::Admin,
            'canProfile' => $this->mayProfile($user),
        ]);
    }

    public function show(Request $request, int $account): Response
    {
        $user = $request->user();
        $a = Account::query()->visibleTo($user)->with(['cluster.region:id,name', 'departments', 'procedures', 'installs.principal:id,name', 'fitScores', 'verifiedBy:id,name'])->findOrFail($account);
        $labels = $this->labels();
        $principals = Principal::orderBy('name')->get(['id', 'name']);
        $rules = FitRule::whereIn('id', FitRule::selectRaw('MAX(id)')->groupBy('principal_id'))->get()->keyBy('principal_id');

        return Inertia::render('Universe/Show', [
            'account' => [
                ...$this->row($a, $labels, null, []),
                'address' => trim(implode(', ', array_filter([$a->address, $a->area, $a->city, $a->pin]))),
                'region' => $a->cluster?->region?->name,
                'departments' => $a->departments->map(fn ($d) => ['specialty' => $labels['specialty'][$d->specialty] ?? $d->specialty, 'beds' => $d->beds, 'ots' => $d->ots, 'cases' => $d->cases])->values(),
                'procedures' => $a->procedures->sortBy(fn ($p) => $labels['procedure'][$p->procedure] ?? $p->procedure)->values()
                    ->map(fn ($p) => ['code' => $p->procedure, 'label' => $labels['procedure'][$p->procedure] ?? $p->procedure, 'perMonth' => $p->per_month]),
                'installs' => $a->installs->map(fn (AccountInstall $i) => ['id' => $i->id, 'category' => $labels['equipment'][$i->category] ?? $i->category,
                    'brand' => $i->principal?->name ?? ($labels['competitor'][$i->competitor] ?? $i->competitor ?? 'Competitor'), 'ours' => $i->principal_id !== null,
                    'model' => $i->model, 'year' => $i->year])->values(),
                'verifiedBy' => $a->verifiedBy?->name,
                'verifiedAt' => $a->verified_at?->format('d M Y'),
            ],
            'fits' => $principals->map(function ($p) use ($a, $rules) {
                $s = $a->fitScores->firstWhere('principal_id', $p->id);
                $r = $rules[$p->id] ?? null;

                return ['principal' => $p->name, 'score' => $s?->score, 'band' => $s && $r ? FitScore::band($s->score, $r->prospect_at, $r->watch_at) : null,
                    'reasons' => $s?->reasons ?? [], 'hasRule' => $r !== null];
            })->sortByDesc('score')->values(),
            'options' => [
                'procedures' => Lookup::options(LookupList::Procedure),
                'equipment' => Lookup::options(LookupList::EquipmentCategory),
                'competitors' => Lookup::options(LookupList::Competitor),
                'principals' => $principals,
            ],
            'canProfile' => $this->mayProfile($user),
        ]);
    }

    public function procedure(Request $request, int $account): RedirectResponse
    {
        $a = $this->profileable($request, $account);
        $data = $request->validate(['procedure' => ['required', Lookup::rule(LookupList::Procedure)], 'per_month' => ['required', 'integer', 'min:0', 'max:5000']]);
        $data['per_month'] === 0
            ? $a->procedures()->where('procedure', $data['procedure'])->delete()
            : $a->procedures()->updateOrCreate(['procedure' => $data['procedure']], ['per_month' => $data['per_month']]);
        $this->fits->forAccount($a);

        return back()->with('status', 'Procedures saved; fit scores updated.');
    }

    public function install(Request $request, int $account): RedirectResponse
    {
        $a = $this->profileable($request, $account);
        $data = $request->validate([
            'category' => ['required', Lookup::rule(LookupList::EquipmentCategory)],
            'principal_id' => ['nullable', 'required_without:competitor', 'integer', Rule::exists('principals', 'id')],
            'competitor' => ['nullable', 'required_without:principal_id', Lookup::rule(LookupList::Competitor)],
            'model' => ['nullable', 'string', 'max:80'],
            'year' => ['nullable', 'integer', 'min:1980', 'max:'.now()->year],
        ], ['principal_id.required_without' => 'Choose whose it is: one of ours or a competitor.', 'competitor.required_without' => 'Choose whose it is: one of ours or a competitor.']);
        if (! empty($data['principal_id'])) {
            $data['competitor'] = null;
        }
        $a->installs()->create([...$data, 'created_by' => $request->user()->id]);
        $this->fits->forAccount($a);

        return back()->with('status', 'Equipment added; fit scores updated.');
    }

    public function removeInstall(Request $request, int $account, int $install): RedirectResponse
    {
        $a = $this->profileable($request, $account);
        $a->installs()->findOrFail($install)->delete();
        $this->fits->forAccount($a);

        return back()->with('status', 'Equipment removed; fit scores updated.');
    }

    /** Field profiling: the user checked this hospital's profile on site. */
    public function verify(Request $request, int $account): RedirectResponse
    {
        $a = $this->profileable($request, $account);
        $a->forceFill(['verified_at' => now(), 'verified_by' => $request->user()->id, 'source' => $a->source === 'BOUGHT_LIST' ? 'FIELD' : $a->source])->save();

        return back()->with('status', 'Marked as verified by field profiling.');
    }

    public function saveSegment(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'filters' => ['array'], 'principal_id' => ['nullable', 'integer', Rule::exists('principals', 'id')]],
            ['name.required' => 'Name the segment.']);
        $filters = UniverseQuery::clean($data['filters'] ?? []);
        abort_if($filters === [], 422, 'Choose at least one filter to save a segment.');
        UniverseSegment::create(['user_id' => $request->user()->id, 'name' => $data['name'], 'filters' => $filters, 'principal_id' => $data['principal_id'] ?? null]);

        return back()->with('status', "Segment “{$data['name']}” saved.");
    }

    public function deleteSegment(Request $request, int $segment): RedirectResponse
    {
        UniverseSegment::where('user_id', $request->user()->id)->findOrFail($segment)->delete();

        return back()->with('status', 'Segment removed.');
    }

    public function rules(Request $request): Response
    {
        $principals = Principal::orderBy('name')->get(['id', 'name', 'code']);
        $all = FitRule::with('creator:id,name')->orderByDesc('version')->get()->groupBy('principal_id');

        return Inertia::render('Universe/FitRules', [
            'principals' => $principals->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name,
                'current' => isset($all[$p->id]) ? $this->ruleView($all[$p->id]->first()) : null,
                'history' => isset($all[$p->id]) ? $all[$p->id]->skip(1)->take(5)->map(fn ($r) => ['version' => $r->version, 'from' => $r->effective_from->format('d M Y'), 'by' => $r->creator?->name])->values() : [],
                'hasSuggestion' => DefaultFitRules::for($p->code, $p->name) !== null,
            ]),
            'kinds' => FitScore::KINDS,
            'options' => [
                'specialties' => Lookup::options(LookupList::Specialty),
                'procedures' => Lookup::options(LookupList::Procedure),
                'equipment' => Lookup::options(LookupList::EquipmentCategory),
            ],
            'canEdit' => $request->user()->role === Role::Admin,
        ]);
    }

    public function saveRule(Request $request, int $principal): RedirectResponse
    {
        abort_unless($request->user()->role === Role::Admin, 403, 'Admin sets the fit rules.');
        $p = Principal::findOrFail($principal);
        if ($request->boolean('suggested')) {
            $this->fits->suggest($request->user(), $p);

            return back()->with('status', "{$p->name}: started from the suggested rule; every hospital is scored.");
        }
        $data = $request->validate([
            'factors' => ['required', 'array', 'max:12'],
            'factors.*.kind' => ['required', Rule::in(FitScore::KINDS)],
            'factors.*.label' => ['required', 'string', 'max:80'],
            'factors.*.weight' => ['required', 'integer', 'min:1', 'max:100'],
            'factors.*.params' => ['nullable', 'array'],
            'prospect_at' => ['required', 'integer', 'min:1', 'max:100'],
            'watch_at' => ['required', 'integer', 'min:1', 'max:100'],
        ]);
        $factors = array_map(fn ($f) => ['kind' => $f['kind'], 'label' => $f['label'], 'weight' => (int) $f['weight'], 'params' => $this->params($f['kind'], $f['params'] ?? [])], $data['factors']);
        $rule = $this->fits->saveRule($request->user(), $p, $factors, (int) $data['prospect_at'], (int) $data['watch_at']);

        return back()->with('status', "{$p->name}: version {$rule->version} saved; every hospital is scored again.");
    }

    /**
     * Only the parameters a kind of factor uses, with their types.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function params(string $kind, array $p): array
    {
        $codes = fn (LookupList $l, mixed $v) => array_values(array_intersect((array) $v, array_column(Lookup::options($l), 'code')));

        return match ($kind) {
            'DEPARTMENT' => ['specialties' => $codes(LookupList::Specialty, $p['specialties'] ?? [])],
            'PROCEDURES' => ['procedures' => $codes(LookupList::Procedure, $p['procedures'] ?? []), 'min' => is_numeric($p['min'] ?? null) ? (int) $p['min'] : null],
            'OTS', 'BEDS' => ['min' => is_numeric($p['min'] ?? null) ? (int) $p['min'] : null],
            'NO_INSTALL', 'NO_COMPETITOR' => ['category' => $codes(LookupList::EquipmentCategory, [$p['category'] ?? ''])[0] ?? null],
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleView(FitRule $r): array
    {
        return ['version' => $r->version, 'from' => $r->effective_from->format('d M Y'), 'factors' => $r->factors, 'prospectAt' => $r->prospect_at, 'watchAt' => $r->watch_at];
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     * @param  list<string>  $alsoFits
     * @return array<string, mixed>
     */
    private function row(Account $a, array $labels, ?FitRule $rule, array $alsoFits): array
    {
        $score = $a->getAttribute('fit_score');
        $reasons = $a->getAttribute('fit_reasons');
        $reasons = is_string($reasons) ? json_decode($reasons, true) : $reasons;
        $procedures = $a->relationLoaded('procedures') ? $a->procedures->sortByDesc('per_month')->take(2)
            ->map(fn ($p) => ($labels['procedure'][$p->procedure] ?? $p->procedure).' '.$p->per_month.' / mo')->all() : [];

        return [
            'id' => $a->id,
            'name' => $a->name,
            'classification' => $labels['class'][$a->classification] ?? $a->classification,
            'customer' => $a->sap_card_code,
            'meta' => implode(' · ', array_filter([$a->beds ? "{$a->beds} beds" : null, $a->ots ? $a->ots.' '.($a->ots === 1 ? 'OT' : 'OTs') : null, ...$procedures, $a->city, $a->cluster?->name === $a->city ? null : $a->cluster?->name])),
            'score' => $score === null ? null : (int) $score,
            'band' => $score !== null && $rule ? FitScore::band((int) $score, $rule->prospect_at, $rule->watch_at) : null,
            'reasons' => collect($reasons ?? [])->where('earned', true)->pluck('label')->values()->all(),
            'alsoFits' => $alsoFits,
            'source' => match (true) {
                $a->sap_card_code !== null => 'SAP BP'.($a->verified_at ? ' · field profiling' : ''),
                $a->verified_at !== null => 'Field profiling · verified',
                $a->source === 'BOUGHT_LIST' => 'Bought list · not verified',
                default => 'Entered in the CRM · not verified',
            },
            'verified' => $a->verified_at !== null || $a->sap_card_code !== null,
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function labels(): array
    {
        $map = fn (LookupList $l) => array_column(Lookup::options($l), 'label', 'code');

        return ['class' => $map(LookupList::AccountClassification), 'specialty' => $map(LookupList::Specialty), 'procedure' => $map(LookupList::Procedure),
            'equipment' => $map(LookupList::EquipmentCategory), 'competitor' => $map(LookupList::Competitor)];
    }

    private function mayProfile(User $user): bool
    {
        return in_array($user->role, [Role::Exec, Role::Rm, Role::Nsm, Role::Marketing, Role::Support, Role::ClinicalApps], true);
    }

    private function profileable(Request $request, int $id): Account
    {
        abort_unless($this->mayProfile($request->user()), 403);

        return Account::query()->visibleTo($request->user())->findOrFail($id);
    }
}
