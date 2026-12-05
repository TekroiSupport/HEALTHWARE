<?php

namespace App\Http\Controllers;

use App\Domain\Doctors\ConsentLedger;
use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\Lookup;
use App\Models\User;
use App\Services\Steward;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Doctors (docs/SPEC.md sections 8.1 and 23.3). A Sales Exec sees the list for
 * their territory; an RM or national role first sees one card per cluster, as in
 * the accepted prototype, and opens a cluster's list.
 */
class DoctorController extends Controller
{
    private const PAGE_SIZE = 50;

    private const FILTERS = ['all', 'kol', 'whatsapp'];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $clusterId = $request->integer('cluster') ?: null;
        $summaryFirst = in_array($user->role->scope()->value, ['T', 'N'], true);

        if ($summaryFirst && $clusterId === null && blank($request->query('q'))) {
            return Inertia::render('Doctors/Clusters', [
                'clusters' => $this->clusterSummary($user),
                'total' => Doctor::query()->visibleTo($user)->count(),
            ]);
        }

        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'all';
        $search = trim((string) $request->query('q', ''));
        $mobile = MobileNumber::normalise($search);
        $labels = $this->labels();

        $doctors = Doctor::query()
            ->visibleTo($user)
            ->when($clusterId, fn (Builder $q) => $q->whereIn('doctors.id', $this->primaryIn($clusterId)))
            ->when($filter === 'kol', fn (Builder $q) => $q->whereNotNull('kol_level'))
            ->when($filter === 'whatsapp', fn (Builder $q) => $q->whereIn('doctors.id', $this->latestGranted('whatsapp')))
            ->when($search !== '', fn (Builder $q) => $mobile !== null
                ? $q->where('mobile', $mobile)
                : $q->where('name', 'like', Like::contains($search)))
            ->with(['accounts:id,name,city', 'consents'])
            ->withMax(['activities as last_contact_at' => fn ($q) => $q->where('status', 'COMPLETED')], 'starts_at')
            ->orderBy('name')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString()
            ->through(fn (Doctor $d) => $this->row($d, $labels));

        return Inertia::render('Doctors/Index', [
            'doctors' => $doctors,
            'filter' => $filter,
            'q' => $search,
            'cluster' => $clusterId ? Cluster::with('region:id,name')->find($clusterId)?->only(['id', 'name']) : null,
            'canPickCluster' => $summaryFirst,
        ]);
    }

    public function show(Request $request, int $doctor): Response|RedirectResponse
    {
        if (! Doctor::whereKey($doctor)->exists() && ($kept = Steward::mergedInto('doctor', $doctor)) !== null) {
            return redirect()->route('doctors.show', $kept)->with('status', 'That doctor was merged into this one.');
        }
        $user = $request->user();
        $d = $this->visible($request, $doctor)->load(['accounts.cluster.region:id,name', 'consents.recorder:id,name']);
        $labels = $this->labels();
        $visibleAccountIds = Account::query()->visibleTo($user)->whereIn('id', $d->accounts->pluck('id'))->pluck('id')->all();

        return Inertia::render('Doctors/Show', [
            'activities' => ActivityController::panel($request->user(), 'doctor_id', $d->id),
            'doctor' => [
                ...$this->row($d, $labels),
                'mobile' => MobileNumber::display($d->mobile),
                'email' => $d->email,
                'remarks' => $d->remarks,
                'specialtyCode' => $d->specialty,
                'kolCode' => $d->kol_level,
                'hospitals' => $d->accounts->sortByDesc('pivot.is_primary')->values()->map(fn (Account $a) => [
                    'id' => $a->id,
                    'name' => $a->name,
                    'city' => $a->city,
                    'cluster' => $a->cluster->region->name.' · '.$a->cluster->name,
                    'designation' => $a->pivot->designation,
                    'primary' => (bool) $a->pivot->is_primary,
                    'visible' => in_array($a->id, $visibleAccountIds, true),
                ]),
                'consentHistory' => $d->consents->sortByDesc(fn ($c) => [$c->recorded_at, $c->id])->values()->map(fn (DoctorConsent $c) => [
                    'channel' => $c->channel === 'whatsapp' ? 'WhatsApp' : 'Email',
                    'granted' => $c->granted,
                    'source' => $labels['source'][$c->source] ?? $c->source,
                    'remarks' => $c->remarks,
                    'by' => $c->recorder?->name,
                    'at' => $c->recorded_at->format('d M Y, H:i'),
                ]),
            ],
            'options' => $this->options(),
            'canEdit' => $user->role->maySell(),
        ]);
    }

    /**
     * Add a new doctor at an account. A mobile that already belongs to a doctor
     * offers to link that doctor instead (one doctor, many hospitals).
     */
    public function store(Request $request, int $account): RedirectResponse
    {
        $a = Account::query()->visibleTo($request->user())->findOrFail($account);
        $data = $this->validated($request);

        if ($data['mobile'] !== null && ($existing = $this->byMobile($request->user(), $data['mobile'])) !== null) {
            return back()->withInput()->with('existingDoctor', [
                'name' => $existing->name,
                'specialty' => $this->labels()['specialty'][$existing->specialty] ?? $existing->specialty,
                'hospital' => $existing->primaryAccount()?->name,
                'mobile' => $data['mobile'],
            ]);
        }

        DB::transaction(function () use ($data, $a, $request) {
            $doctor = new Doctor(collect($data)->except('designation')->all());
            $doctor->company = $request->user()->company;
            $doctor->created_by = $request->user()->id;
            $doctor->save();
            $doctor->accounts()->attach($a->id, ['is_primary' => true, 'designation' => $data['designation'] ?? null]);
        });

        return back()->with('status', 'Doctor added.');
    }

    /**
     * Link a doctor who already exists (found by mobile) to this account too.
     */
    public function link(Request $request, int $account): RedirectResponse
    {
        $a = Account::query()->visibleTo($request->user())->findOrFail($account);
        $data = $request->validate(['mobile' => ['required', 'string'], 'designation' => ['nullable', 'string', 'max:80']]);

        $doctor = $this->byMobile($request->user(), (string) MobileNumber::normalise($data['mobile']));
        if ($doctor === null) {
            throw ValidationException::withMessages(['mobile' => 'No doctor has this mobile number.']);
        }
        if ($doctor->accounts()->whereKey($a->id)->exists()) {
            return back()->with('status', "{$doctor->name} is already at this account.");
        }

        $doctor->accounts()->attach($a->id, ['is_primary' => false, 'designation' => $data['designation'] ?? null]);

        return back()->with('status', "{$doctor->name} linked to {$a->name}.");
    }

    public function unlink(Request $request, int $account, int $doctor): RedirectResponse
    {
        $a = Account::query()->visibleTo($request->user())->findOrFail($account);
        $d = $a->doctors()->findOrFail($doctor);

        if ($d->accounts()->count() === 1) {
            throw ValidationException::withMessages(['doctor' => 'A doctor needs at least one hospital. Link the other hospital first.']);
        }

        DB::transaction(function () use ($a, $d) {
            $wasPrimary = (bool) $d->pivot->is_primary;
            $d->accounts()->detach($a->id);
            if ($wasPrimary) {
                $next = $d->accounts()->orderBy('accounts.id')->first();
                $d->accounts()->updateExistingPivot($next->id, ['is_primary' => true]);
            }
        });

        return back()->with('status', "{$d->name} removed from {$a->name}.");
    }

    public function update(Request $request, int $doctor): RedirectResponse
    {
        $d = $this->visible($request, $doctor);
        $data = collect($this->validated($request, $d))->except('designation')->all();

        if ($data['mobile'] !== null && ($other = $this->byMobile($request->user(), $data['mobile'])) !== null && $other->id !== $d->id) {
            throw ValidationException::withMessages(['mobile' => "This mobile belongs to {$other->name}."]);
        }

        $d->update($data);

        return back()->with('status', 'Doctor saved.');
    }

    public function makePrimary(Request $request, int $doctor, int $account): RedirectResponse
    {
        $d = $this->visible($request, $doctor);
        abort_unless($d->accounts()->whereKey($account)->exists(), 404);

        DB::transaction(function () use ($d, $account) {
            DB::table('account_doctor')->where('doctor_id', $d->id)->update(['is_primary' => false]);
            DB::table('account_doctor')->where('doctor_id', $d->id)->where('account_id', $account)->update(['is_primary' => true]);
        });

        return back()->with('status', 'Primary hospital changed.');
    }

    /**
     * Record a grant or a withdrawal. Never changes earlier records.
     */
    public function recordConsent(Request $request, int $doctor): RedirectResponse
    {
        $d = $this->visible($request, $doctor);
        $data = $request->validate([
            'channel' => ['required', Rule::in(ConsentLedger::CHANNELS)],
            'granted' => ['required', 'boolean'],
            'source' => ['required', Lookup::rule(LookupList::ConsentSource)],
            'remarks' => [Rule::requiredIf($request->input('source') === LookupList::OTHER), 'nullable', 'string', 'max:250'],
        ]);

        $d->consents()->create([
            ...$data,
            'granted' => (bool) $data['granted'],
            'recorded_by' => $request->user()->id,
            'recorded_at' => now(),
        ]);

        $channel = $data['channel'] === 'whatsapp' ? 'WhatsApp' : 'email';

        return back()->with('status', $data['granted'] ? "Consent for {$channel} recorded." : "Withdrawal for {$channel} recorded.");
    }

    private function visible(Request $request, int $id): Doctor
    {
        return Doctor::query()->visibleTo($request->user())->with('accounts', 'consents')->findOrFail($id);
    }

    private function byMobile(User $user, string $mobile): ?Doctor
    {
        return Doctor::where('company', $user->company)->where('mobile', $mobile)->with('accounts')->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Doctor $doctor = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'specialty' => ['required', Lookup::rule(LookupList::Specialty)],
            'focus' => ['nullable', 'string', 'max:120'],
            'kol_level' => ['nullable', Lookup::rule(LookupList::KolLevel)],
            'mobile' => ['nullable', 'string', function ($attr, $value, $fail) {
                if (MobileNumber::normalise($value) === null) {
                    $fail('Give an Indian mobile number: ten digits starting 6 to 9.');
                }
            }],
            'email' => ['nullable', 'email', 'max:120'],
            'designation' => ['nullable', 'string', 'max:80'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $data['mobile'] = MobileNumber::normalise($data['mobile'] ?? null);
        $data['name'] = 'Dr. '.trim(preg_replace('/^dr\.?\s+/i', '', trim($data['name'])) ?? '');

        return $data;
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     * @return array<string, mixed>
     */
    private function row(Doctor $d, array $labels): array
    {
        $primary = $d->primaryAccount();
        $consent = $d->consentNow();

        return [
            'id' => $d->id,
            'name' => $d->name,
            'specialty' => $labels['specialty'][$d->specialty] ?? $d->specialty,
            'focus' => $d->focus,
            'kol' => $labels['kol'][$d->kol_level] ?? null,
            'hospital' => $primary?->name,
            'city' => $primary?->city,
            'otherHospitals' => max(0, $d->accounts->count() - 1),
            'whatsapp' => $consent['whatsapp']['granted'],
            'email' => $consent['email']['granted'],
            'whatsappSince' => $consent['whatsapp']['since']?->format('d M Y'),
            'lastContact' => $d->last_contact_at ? Carbon::parse($d->last_contact_at)->format('d M') : null,
            'emailSince' => $consent['email']['since']?->format('d M Y'),
        ];
    }

    /**
     * Ids of doctors whose primary hospital is in the cluster.
     */
    private function primaryIn(int $clusterId): \Illuminate\Database\Query\Builder
    {
        return DB::table('account_doctor')
            ->join('accounts', 'accounts.id', '=', 'account_doctor.account_id')
            ->where('account_doctor.is_primary', true)
            ->where('accounts.cluster_id', $clusterId)
            ->select('account_doctor.doctor_id');
    }

    /**
     * Ids of doctors whose latest consent on the channel is a grant.
     */
    private function latestGranted(string $channel): \Illuminate\Database\Query\Builder
    {
        return DB::table('doctor_consents as c')
            ->where('c.channel', $channel)
            ->where('c.granted', true)
            ->whereNotExists(fn ($q) => $q->from('doctor_consents as later')
                ->whereColumn('later.doctor_id', 'c.doctor_id')
                ->where('later.channel', $channel)
                ->where(fn ($q) => $q->whereColumn('later.recorded_at', '>', 'c.recorded_at')
                    ->orWhere(fn ($q) => $q->whereColumn('later.recorded_at', 'c.recorded_at')->whereColumn('later.id', '>', 'c.id'))))
            ->select('c.doctor_id');
    }

    /**
     * One card per cluster the user covers: doctors (by primary hospital), KOLs, % with WhatsApp consent.
     *
     * @return list<array<string, mixed>>
     */
    private function clusterSummary(User $user): array
    {
        $rows = DB::table('account_doctor as ad')
            ->join('accounts as a', 'a.id', '=', 'ad.account_id')
            ->join('doctors as d', 'd.id', '=', 'ad.doctor_id')
            ->where('ad.is_primary', true)
            ->where('d.company', $user->company)
            ->whereIn('ad.doctor_id', Doctor::query()->visibleTo($user)->select('doctors.id'))
            ->groupBy('a.cluster_id')
            ->selectRaw('a.cluster_id, COUNT(*) AS doctors, SUM(CASE WHEN d.kol_level IS NULL THEN 0 ELSE 1 END) AS kols')
            ->get()->keyBy('cluster_id');

        $wa = DB::table('account_doctor as ad')
            ->join('accounts as a', 'a.id', '=', 'ad.account_id')
            ->where('ad.is_primary', true)
            ->whereIn('ad.doctor_id', $this->latestGranted('whatsapp'))
            ->groupBy('a.cluster_id')
            ->selectRaw('a.cluster_id, COUNT(*) AS n')
            ->pluck('n', 'cluster_id');

        $clusterIds = $user->territoryClusterIds();
        $owners = User::whereIn('role', [Role::Exec->value])->with('clusters:id')->get(['id', 'name']);

        return Cluster::with('region:id,name')
            ->whereHas('region', fn ($q) => $q->where('company', $user->company))
            ->when($clusterIds !== null, fn ($q) => $q->whereIn('id', $clusterIds))
            ->get()
            ->map(function (Cluster $c) use ($rows, $wa, $owners) {
                $n = (int) ($rows[$c->id]->doctors ?? 0);

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'region' => $c->region->name,
                    'execs' => $owners->filter(fn ($u) => $u->clusters->contains('id', $c->id))->pluck('name')->values(),
                    'doctors' => $n,
                    'kols' => (int) ($rows[$c->id]->kols ?? 0),
                    'whatsappPercent' => $n === 0 ? 0 : (int) round(100 * (int) ($wa[$c->id] ?? 0) / $n),
                ];
            })
            ->sortByDesc('doctors')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return [
            'specialties' => Lookup::options(LookupList::Specialty),
            'kolLevels' => Lookup::options(LookupList::KolLevel),
            'sources' => Lookup::options(LookupList::ConsentSource),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function labels(): array
    {
        return [
            'specialty' => array_column(Lookup::options(LookupList::Specialty), 'label', 'code'),
            'kol' => array_column(Lookup::options(LookupList::KolLevel), 'label', 'code'),
            'source' => array_column(Lookup::options(LookupList::ConsentSource), 'label', 'code'),
        ];
    }
}
