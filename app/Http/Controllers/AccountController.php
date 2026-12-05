<?php

namespace App\Http\Controllers;

use App\Domain\Accounts\Ageing;
use App\Domain\Accounts\DuplicateCheck;
use App\Domain\Accounts\IndianState;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Territory\ClusterResolver;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\QueueItem;
use App\Models\SapPartner;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\SapAccountFinancials;
use App\Services\AccountSummaries;
use App\Services\Steward;
use App\Services\Territory;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounts list, create with "search before create", view and edit (docs/SPEC.md section 8.1).
 */
class AccountController extends Controller
{
    private const PAGE_SIZE = 50;

    private const FILTERS = ['all', 'mine', 'cluster', 'key', 'government'];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'all';
        $search = trim((string) $request->query('q', ''));

        $accounts = Account::query()
            ->visibleTo($user)
            ->with(['cluster.region:id,name', 'owner:id,name'])
            ->when($filter === 'mine', fn (Builder $q) => $q->where('owner_id', $user->id))
            ->when($filter === 'cluster', fn (Builder $q) => $q->whereIn('cluster_id', $user->territoryClusterIds() ?? []))
            ->when($filter === 'key', fn (Builder $q) => $q->where('tag', 'KEY'))
            ->when($filter === 'government', fn (Builder $q) => $q->where('classification', 'GOVERNMENT'))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', Like::contains($search))
                ->orWhere('city', 'like', Like::contains($search))
                ->orWhere('sap_card_code', $search)))
            ->orderBy('name')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString()
            ->through(fn (Account $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'tag' => $a->tag,
                'place' => trim(($a->area ? $a->area.', ' : '').$a->city),
                'sapCode' => $a->sap_card_code,
                'classification' => $a->classification,
                'region' => $a->cluster->region->name,
                'cluster' => $a->cluster->name,
                'owner' => $a->owner?->name,
            ]);

        return Inertia::render('Accounts/Index', [
            'accounts' => $accounts,
            'filter' => $filter,
            'q' => $search,
            'labels' => $this->labels(),
            'canCreate' => $user->role->maySell(),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Accounts/Form', [
            'account' => null,
            // from "create the account first" on a lead
            'prefill' => array_filter([
                'name' => mb_substr((string) $request->query('name', ''), 0, 150),
                'city' => mb_substr((string) $request->query('city', ''), 0, 80),
                'pin' => ClusterResolver::normalisePin((string) $request->query('pin', '')),
            ]),
            'options' => $this->options($request->user()),
            'canChangeCluster' => true,
            'duplicates' => $request->session()->get('duplicates', []),
        ]);
    }

    public function store(Request $request, Territory $territory): RedirectResponse
    {
        $user = $request->user();
        $data = $this->validated($request, $territory);

        $new = ['name' => $data['name'], 'city' => $data['city'], 'gstin' => $data['gstin'] ?? null, 'phones' => [$data['phone'] ?? null]];
        $matches = DuplicateCheck::matches($new, $this->candidates($user->company, $data)
            ->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'city' => $a->city, 'gstin' => $a->gstin, 'phones' => [$a->phone]]));
        // SAP customers and leads too (section 8.1), unless already an account in the CRM
        $sapMatches = DuplicateCheck::matches($new, $this->sapCandidates($user->company, $data)->map(fn (SapPartner $p) => $p->asCandidate()));

        if (($matches !== [] || $sapMatches !== []) && blank($request->input('duplicate_reason'))) {
            // Show the existing accounts (name, city, owner only: they may belong to another team).
            $existing = Account::with('owner:id,name')->findMany(array_column($matches, 'id'))->keyBy('id');
            $partners = SapPartner::findMany(array_map(fn ($m) => substr($m['id'], 4), $sapMatches))->keyBy('card_code');

            return back()->withInput()->with('duplicates', [
                ...array_map(fn ($m) => [
                    'id' => $m['id'],
                    'name' => $existing[$m['id']]->name,
                    'city' => $existing[$m['id']]->city,
                    'owner' => $existing[$m['id']]->owner?->name,
                    'reasons' => $m['reasons'],
                ], $matches),
                ...array_map(fn ($m) => [
                    'id' => $m['id'],
                    'name' => $partners[substr($m['id'], 4)]->name,
                    'city' => (string) $partners[substr($m['id'], 4)]->city,
                    'sap' => substr($m['id'], 4).' · '.$partners[substr($m['id'], 4)]->typeLabel().' in SAP',
                    'reasons' => $m['reasons'],
                ], $sapMatches),
            ]);
        }
        $matches = [...$matches, ...$sapMatches];

        $account = DB::transaction(function () use ($data, $user, $request, $matches) {
            $account = new Account($data);
            $account->company = $user->company;
            $account->owner_id = $user->id;
            $account->created_by = $user->id;
            $account->duplicate_reason = $matches === [] ? null : (string) $request->input('duplicate_reason');
            $account->save();

            return $account;
        });

        return redirect()->route('accounts.show', $account)->with('status', 'Account created.');
    }

    public function show(Request $request, int $account): Response|RedirectResponse
    {
        if (! Account::whereKey($account)->exists() && ($kept = Steward::mergedInto('account', $account)) !== null) {
            return redirect()->route('accounts.show', $kept)->with('status', 'That hospital was merged into this one.');
        }
        $a = $this->visible($request, $account)->load(['cluster.region:id,name', 'owner:id,name', 'departments', 'doctors.consents']);
        $opportunities = Opportunity::query()->visibleTo($request->user())->where('account_id', $a->id)
            ->with(['principal:id,name', 'owner:id,name'])->orderByDesc('created_at')->limit(50)->get()
            ->map(fn ($o) => ['id' => $o->id, 'title' => $o->title, 'stage' => $o->stage->value, 'stageLabel' => $o->stage->label(),
                'value' => (float) $o->expected_value, 'principal' => $o->principal->name, 'owner' => $o->owner?->name,
                'closeOn' => $o->expected_close_on->format('M Y')]);
        $labels = $this->labels();

        return Inertia::render('Accounts/Show', [
            'activities' => ActivityController::panel($request->user(), 'account_id', $a->id),
            // the Account 360 summary (section 17), after the page shows
            'summary' => Inertia::defer(fn () => app(AccountSummaries::class)->for($request->user(), $a), 'summary'),
            'sap' => $this->sapPanel($request->user(), $a),
            // read live from SAP only when the Financials tab asks for it
            'financials' => Inertia::optional(fn () => $a->sap_card_code === null ? null : $this->financials($a->sap_card_code)),
            'account' => [
                'id' => $a->id,
                'name' => $a->name,
                'classification' => $labels['classification'][$a->classification] ?? $a->classification,
                'tag' => $labels['tag'][$a->tag] ?? null,
                'address' => $a->address,
                'area' => $a->area,
                'city' => $a->city,
                'state' => IndianState::name($a->state),
                'pin' => $a->pin,
                'region' => $a->cluster->region->name,
                'cluster' => $a->cluster->name,
                'owner' => $a->owner?->name,
                'phone' => $a->phone,
                'email' => $a->email,
                'website' => $a->website,
                'gstin' => $a->gstin,
                'beds' => $a->beds,
                'ots' => $a->ots,
                'sapCode' => $a->sap_card_code,
                'remarks' => $a->remarks,
                'departments' => $a->departments->sortBy(fn ($d) => $labels['specialty'][$d->specialty] ?? $d->specialty)->values()->map(fn ($d) => [
                    'id' => $d->id,
                    'specialty' => $d->specialty,
                    'specialtyLabel' => $labels['specialty'][$d->specialty] ?? $d->specialty,
                    'beds' => $d->beds,
                    'ots' => $d->ots,
                    'cases' => $d->cases,
                    'equipment' => $d->equipment,
                ]),
            ],
            'doctors' => $a->doctors->sortBy('name')->values()->map(function ($d) use ($labels) {
                $consent = $d->consentNow();

                return [
                    'id' => $d->id,
                    'name' => $d->name,
                    'specialty' => $labels['specialty'][$d->specialty] ?? $d->specialty,
                    'designation' => $d->pivot->designation,
                    'primary' => (bool) $d->pivot->is_primary,
                    'kol' => $d->kol_level !== null,
                    'whatsapp' => $consent['whatsapp']['granted'],
                    'email' => $consent['email']['granted'],
                ];
            }),
            'opportunities' => $opportunities,
            'specialties' => Lookup::options(LookupList::Specialty),
            'kolLevels' => Lookup::options(LookupList::KolLevel),
            'existingDoctor' => $request->session()->get('existingDoctor'),
            'canEdit' => $request->user()->role->maySell(),
            // the site QR sheet: the owner, managers, Sales Support, Admin (section 14)
            'canSiteQr' => in_array($request->user()->role, [Role::Admin, Role::Support, Role::Rm, Role::Nsm], true) || $a->owner_id === $request->user()->id,
        ]);
    }

    public function edit(Request $request, int $account): Response
    {
        $a = $this->visible($request, $account);

        return Inertia::render('Accounts/Form', [
            'account' => $a->only(['id', 'name', 'classification', 'tag', 'address', 'area', 'city', 'state', 'pin', 'cluster_id', 'phone', 'email', 'website', 'gstin', 'beds', 'ots', 'remarks']),
            'options' => $this->options($request->user()),
            'canChangeCluster' => in_array($request->user()->role, [Role::Rm, Role::Nsm], true),
            'duplicates' => [],
        ]);
    }

    public function update(Request $request, int $account, Territory $territory): RedirectResponse
    {
        $a = $this->visible($request, $account);
        $data = $this->validated($request, $territory, $a);

        if ((int) $data['cluster_id'] !== $a->cluster_id
            && ! Account::mayChangeCluster($request->user(), $a->cluster, Cluster::findOrFail($data['cluster_id']))) {
            throw ValidationException::withMessages([
                'cluster_id' => 'Moving an account to another cluster moves it to another team. Ask your Regional Manager.',
            ]);
        }

        $a->update($data);

        return redirect()->route('accounts.show', $a)->with('status', 'Account saved.');
    }

    public function storeDepartment(Request $request, int $account): RedirectResponse
    {
        $a = $this->visible($request, $account);
        $data = $this->validatedDepartment($request);

        if ($a->departments()->where('specialty', $data['specialty'])->exists()) {
            throw ValidationException::withMessages(['specialty' => 'This department is already on the account.']);
        }

        $a->departments()->create($data);

        return back()->with('status', 'Department added.');
    }

    public function updateDepartment(Request $request, int $account, int $department): RedirectResponse
    {
        $a = $this->visible($request, $account);
        $d = $a->departments()->findOrFail($department);
        $data = $this->validatedDepartment($request);

        if ($data['specialty'] !== $d->specialty && $a->departments()->where('specialty', $data['specialty'])->exists()) {
            throw ValidationException::withMessages(['specialty' => 'This department is already on the account.']);
        }

        $d->update($data);

        return back()->with('status', 'Department saved.');
    }

    public function destroyDepartment(Request $request, int $account, int $department): RedirectResponse
    {
        $this->visible($request, $account)->departments()->findOrFail($department)->delete();

        return back()->with('status', 'Department removed.');
    }

    /**
     * An account the user may see, or 404 (never 403, so other teams' ids reveal nothing).
     */
    /**
     * A new Account 360 summary, written by the AI when it is on (section 17).
     */
    public function summarise(Request $request, int $account, AccountSummaries $summaries): RedirectResponse
    {
        $summaries->for($request->user(), $this->visible($request, $account), refresh: true);

        return back();
    }

    private function visible(Request $request, int $id): Account
    {
        return Account::query()->visibleTo($request->user())->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Territory $territory, ?Account $account = null): array
    {
        // The cluster follows the PIN code when the map knows it (section 3.3).
        if ($account === null && blank($request->input('cluster_id'))) {
            $found = $territory->resolver()->resolve($request->input('pin'), $request->input('city'));
            $request->merge(['cluster_id' => $found['cluster']]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'classification' => ['required', Lookup::rule(LookupList::AccountClassification)],
            'tag' => ['nullable', Lookup::rule(LookupList::AccountTag)],
            'address' => ['required', 'string', 'max:250'],
            'area' => ['nullable', 'string', 'max:80'],
            'city' => ['required', 'string', 'max:80'],
            'state' => ['nullable', Rule::in(array_keys(IndianState::ALL))],
            'pin' => ['nullable', 'string', function ($attr, $value, $fail) {
                if (ClusterResolver::normalisePin($value) === null) {
                    $fail('A PIN code is six digits, not starting with 0.');
                }
            }],
            'cluster_id' => ['required', 'integer', function ($attr, $value, $fail) use ($request) {
                if (! Cluster::whereKey($value)->whereHas('region', fn ($q) => $q->where('company', $request->user()->company))->exists()) {
                    $fail('Choose the cluster.');
                }
            }],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:120'],
            'website' => ['nullable', 'string', 'max:150'],
            'gstin' => ['nullable', 'string', function ($attr, $value, $fail) use ($request) {
                $gstin = DuplicateCheck::gstin($value);
                if ($gstin === null) {
                    $fail('A GSTIN has 15 characters, starting with the two-digit state code.');
                } elseif (IndianState::exists($request->input('state')) && ! IndianState::gstinMatches($gstin, $request->input('state'))) {
                    $fail('This GSTIN is not from '.IndianState::name($request->input('state')).'. Check the state or the GSTIN.');
                }
            }],
            'beds' => ['nullable', 'integer', 'min:0', 'max:20000'],
            'ots' => ['nullable', 'integer', 'min:0', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], [
            'cluster_id.required' => 'The PIN code is not in the territory list yet: choose the cluster.',
            'state.in' => 'Choose the state from the list.',
        ]);

        $data['pin'] = ClusterResolver::normalisePin($data['pin'] ?? null);
        $data['gstin'] = DuplicateCheck::gstin($data['gstin'] ?? null);
        // a GSTIN says which state the customer is registered in
        $data['state'] = ($data['state'] ?? null) ?: IndianState::fromGstin($data['gstin']);
        $data['cluster_id'] = (int) $data['cluster_id'];

        return $data;
    }

    /**
     * Accounts worth comparing with a new one: same city, same GSTIN, or a phone
     * ending in the same ten digits. Narrowed in SQL so the check stays fast with
     * thousands of hospitals; DuplicateCheck makes the final decision.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Account>
     */
    private function candidates(string $company, array $data): Collection
    {
        $phone = substr(preg_replace('/\D+/', '', (string) ($data['phone'] ?? '')) ?? '', -10);

        return Account::where('company', $company)
            ->where(fn (Builder $q) => $q
                ->whereRaw('LOWER(city) = ?', [mb_strtolower(trim($data['city']))])
                ->when($data['gstin'] ?? null, fn (Builder $q, string $gstin) => $q->orWhere('gstin', $gstin))
                ->when(strlen($phone) === 10, fn (Builder $q) => $q->orWhere('phone', 'like', '%'.substr($phone, -4))))
            ->limit(500)
            ->get(['id', 'name', 'city', 'gstin', 'phone']);
    }

    /**
     * SAP customers and leads that could be this account and are not linked to one yet.
     *
     * @param  array<string, mixed>  $data  name, city, gstin, phone
     * @return Collection<int, SapPartner>
     */
    private function sapCandidates(string $company, array $data): Collection
    {
        $phone = substr(preg_replace('/\D+/', '', (string) ($data['phone'] ?? '')) ?? '', -10);

        return SapPartner::where('company', $company)
            ->whereNotIn('card_code', Account::whereNotNull('sap_card_code')->select('sap_card_code'))
            ->where(fn (Builder $q) => $q
                ->whereRaw('LOWER(city) = ?', [mb_strtolower(trim((string) $data['city']))])
                ->when($data['gstin'] ?? null, fn (Builder $q, string $gstin) => $q->orWhere('gstin', $gstin))
                ->when(strlen($phone) === 10, fn (Builder $q) => $q->orWhere('phone1', 'like', '%'.substr($phone, -4))
                    ->orWhere('phone2', 'like', '%'.substr($phone, -4))->orWhere('cellular', 'like', '%'.substr($phone, -4))))
            ->limit(500)
            ->get();
    }

    /**
     * Sales Support and Finance link an account to its SAP customer or lead (sections 6, 8.2).
     */
    public function linkSap(Request $request, int $account): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::mayLinkSap($user), 403);
        $a = $this->visible($request, $account);
        $data = $request->validate(['card_code' => ['required', 'string', 'max:15']], ['card_code.required' => 'Choose the SAP customer.']);

        $partner = SapPartner::where('company', $a->company)->find($data['card_code']);
        $problem = match (true) {
            $partner === null => 'That customer is not in SAP (or not copied yet).',
            $a->sap_card_code !== null => "This account is already linked to {$a->sap_card_code}.",
            QueueItem::where(['record_type' => 'account', 'record_id' => $a->id, 'doc_type' => DocumentType::BusinessPartner->value])->exists() => 'The CRM is already creating this customer in SAP. Wait for it, or ask Admin to remove the posting first.',
            ($other = Account::where('sap_card_code', $partner->card_code)->first()) !== null => "{$partner->card_code} is already the SAP customer of {$other->name}.",
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['card_code' => $problem]);
        }

        // fill what the account lacks from SAP; never overwrite what the CRM has
        $fill = [];
        if ($a->state === null && IndianState::exists($partner->state)) {
            $fill['state'] = $partner->state;
        }
        $gstin = DuplicateCheck::gstin($partner->gstin);
        if ($a->gstin === null && $gstin !== null && IndianState::gstinMatches($gstin, $fill['state'] ?? $a->state)) {
            $fill['gstin'] = $gstin;
        }
        $a->forceFill([...$fill, 'sap_card_code' => $partner->card_code, 'sap_linked_by' => $user->id, 'sap_linked_at' => now()])->save();

        return back()->with('status', "Linked to {$partner->card_code} {$partner->name}. Quotations now post to this customer, and its SAP financials show here.");
    }

    /**
     * @return array<string, mixed>
     */
    private function sapPanel(User $user, Account $a): array
    {
        $partner = $a->sap_card_code ? SapPartner::find($a->sap_card_code) : null;
        $canLink = self::mayLinkSap($user) && $a->sap_card_code === null;

        return [
            'code' => $a->sap_card_code,
            'name' => $partner?->name,
            'type' => $partner?->typeLabel(),
            'linkedBy' => $a->sap_linked_by ? User::whereKey($a->sap_linked_by)->value('name') : null,
            'linkedAt' => $a->sap_linked_at?->format('j M Y'),
            'canLink' => $canLink,
            'candidates' => $canLink ? collect(DuplicateCheck::matches(
                ['name' => $a->name, 'city' => $a->city, 'gstin' => $a->gstin, 'phones' => [$a->phone]],
                $this->sapCandidates($a->company, ['name' => $a->name, 'city' => $a->city, 'gstin' => $a->gstin, 'phone' => $a->phone])->map(fn (SapPartner $p) => $p->asCandidate()),
            ))->take(10)->map(function ($m) {
                $p = SapPartner::find(substr($m['id'], 4));

                return ['code' => $p->card_code, 'name' => $p->name, 'city' => $p->city, 'type' => $p->typeLabel(), 'gstin' => $p->gstin, 'reasons' => $m['reasons']];
            })->values() : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function financials(string $cardCode): array
    {
        try {
            $f = app(SapAccountFinancials::class)->for($cardCode, now()->subYears(3)->toDateString());
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'SAP could not be read just now. Try again in a minute.'];
        }
        $today = now()->toDateString();

        return [
            ...$f,
            'openInvoices' => array_map(fn ($i) => [...$i, 'daysOverdue' => Ageing::daysOverdue($i['due'], $today)], $f['openInvoices']),
            'ageing' => Ageing::summary($f['openInvoices'], $today, $f['credits']),
        ];
    }

    public static function mayLinkSap(User $user): bool
    {
        return $user->hasRole(Role::Support) || $user->hasRole(Role::Finance);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedDepartment(Request $request): array
    {
        return $request->validate([
            'specialty' => ['required', Lookup::rule(LookupList::Specialty)],
            'beds' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'ots' => ['nullable', 'integer', 'min:0', 'max:200'],
            'cases' => ['nullable', 'string', 'max:250'],
            'equipment' => ['nullable', 'string', 'max:250'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function options(User $user): array
    {
        return [
            'classifications' => Lookup::options(LookupList::AccountClassification),
            'tags' => Lookup::options(LookupList::AccountTag),
            'states' => IndianState::options(),
            'clusters' => Cluster::with('region:id,name')
                ->whereHas('region', fn ($q) => $q->where('company', $user->company))
                ->where('active', true)
                ->get()
                ->sortBy(fn (Cluster $c) => $c->region->name.' '.$c->name)
                ->values()
                ->map(fn (Cluster $c) => ['id' => $c->id, 'label' => $c->region->name.' · '.$c->name]),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function labels(): array
    {
        return [
            'classification' => array_column(Lookup::options(LookupList::AccountClassification), 'label', 'code'),
            'tag' => array_column(Lookup::options(LookupList::AccountTag), 'label', 'code'),
            'specialty' => array_column(Lookup::options(LookupList::Specialty), 'label', 'code'),
        ];
    }
}
