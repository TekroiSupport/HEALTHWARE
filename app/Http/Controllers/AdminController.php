<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditDiff;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\Lookup;
use App\Models\Region;
use App\Models\User;
use App\Services\AdminUsers;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin (docs/SPEC.md section 23.8; prototype "Admin"): users and territory, picklists and the
 * audit log, under the header tiles. Every change writes an audit row.
 */
class AdminController extends Controller
{
    public function __construct(private readonly AdminUsers $users, private readonly Audit $audit) {}

    public function users(Request $request): Response
    {
        $admin = $request->user();
        $q = trim((string) $request->query('q', ''));
        $role = Role::tryFrom((string) $request->query('role'));
        $show = in_array($request->query('show'), ['active', 'off', 'all'], true) ? $request->query('show') : 'active';
        $page = User::where('company', $admin->company)
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')->orWhere('email', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->when($role, fn ($b) => $b->where('role', $role))
            ->when($show !== 'all', fn ($b) => $b->where('active', $show === 'active'))
            ->with(['manager:id,name', 'regions:id,name', 'clusters:id,name'])->orderBy('name')->paginate(50)->withQueryString();

        return Inertia::render('Admin/Users', [
            ...$this->frame('users', $admin),
            'users' => collect($page->items())->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'mobile' => $u->mobile, 'role' => $u->role->value, 'roleLabel' => $u->role->label(),
                'managerId' => $u->manager_id, 'manager' => $u->manager?->name, 'slp' => $u->sap_slp_code, 'dealer' => $u->dealer_card_code,
                'regions' => $u->regions->pluck('id'), 'clusters' => $u->clusters->pluck('id'),
                'territory' => $u->regions->pluck('name')->merge($u->clusters->pluck('name'))->join(', '),
                'active' => (bool) $u->active, 'lastLogin' => $u->last_login_at?->format('d M Y'), 'self' => $u->id === $admin->id,
            ]),
            'pages' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(), 'total' => $page->total()],
            'filters' => ['q' => $q, 'role' => $role?->value, 'show' => $show],
            'options' => [
                'roles' => array_map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()], Role::cases()),
                'managers' => User::where('company', $admin->company)->where('active', true)->whereIn('role', [Role::Rm, Role::Nsm])->orderBy('name')->get(['id', 'name', 'role'])
                    ->map(fn ($m) => ['id' => $m->id, 'label' => "{$m->name} · {$m->role->label()}"]),
                'regions' => Region::where('company', $admin->company)->orderBy('name')->get(['id', 'name']),
                'clusters' => Cluster::with('region:id,name')->whereHas('region', fn ($r) => $r->where('company', $admin->company))->get()
                    ->sortBy(fn ($c) => $c->region->name.' '.$c->name)->values()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'region' => $c->region->name]),
            ],
            'created' => $request->session()->get('password'),
        ]);
    }

    public function storeUser(Request $request): RedirectResponse
    {
        $data = $this->userData($request);
        $out = $this->users->create($request->user(), $data);

        return back()->with('status', "{$out['user']->name} can now sign in.")
            ->with('password', ['name' => $out['user']->name, 'email' => $out['user']->email, 'password' => $out['password']]);
    }

    public function updateUser(Request $request, int $user): RedirectResponse
    {
        $u = User::where('company', $request->user()->company)->findOrFail($user);
        $this->users->update($request->user(), $u, $this->userData($request, $u));

        return back()->with('status', "{$u->name} saved.");
    }

    public function resetPassword(Request $request, int $user): RedirectResponse
    {
        $u = User::where('company', $request->user()->company)->findOrFail($user);
        abort_if($u->id === $request->user()->id, 422, 'Change your own password from your profile.');
        $password = $this->users->resetPassword($request->user(), $u);

        return back()->with('status', "{$u->name} has a new temporary password and was signed out everywhere.")
            ->with('password', ['name' => $u->name, 'email' => $u->email, 'password' => $password]);
    }

    public function picklists(Request $request): Response
    {
        $list = LookupList::tryFrom((string) $request->query('list')) ?? LookupList::LeadSource;
        $counts = Lookup::selectRaw('list, SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END) AS n')->groupBy('list')->pluck('n', 'list');

        return Inertia::render('Admin/Picklists', [
            ...$this->frame('picklists', $request->user()),
            'lists' => collect(LookupList::cases())->map(fn (LookupList $l) => ['value' => $l->value, 'title' => $l->title(), 'count' => (int) ($counts[$l->value] ?? 0), 'fixed' => $l->fixed()])
                ->sortBy('title')->values(),
            'list' => ['value' => $list->value, 'title' => $list->title(), 'fixed' => $list->fixed()],
            'items' => Lookup::where('list', $list->value)->orderByDesc('active')->orderBy('sort')->orderBy('label')->get()
                ->map(fn (Lookup $l) => ['id' => $l->id, 'code' => $l->code, 'label' => $l->label, 'sort' => $l->sort, 'active' => $l->active,
                    'locked' => in_array($l->code, $list->lockedCodes(), true)]),
        ]);
    }

    public function addValue(Request $request): RedirectResponse
    {
        $data = $request->validate(['list' => ['required', Rule::in(array_map(fn ($l) => $l->value, LookupList::cases()))], 'label' => ['required', 'string', 'max:100']],
            ['label.required' => 'Type the new value.']);
        $list = LookupList::from($data['list']);
        abort_if($list->fixed(), 422, "{$list->title()} is a fixed list: rename its values, but add none.");
        $label = trim($data['label']);
        $code = Str::upper(Str::limit(Str::slug($label, '_'), 40, ''));
        if ($code === '' || Lookup::where('list', $list->value)->where(fn ($w) => $w->where('code', $code)->orWhereRaw('LOWER(label) = ?', [mb_strtolower($label)]))->exists()) {
            return back()->withErrors(['label' => "“{$label}” is in the list already (it may be retired: restore it)."]);
        }
        $l = Lookup::create(['list' => $list->value, 'code' => $code, 'label' => $label, 'sort' => (int) Lookup::where('list', $list->value)->max('sort') + 10, 'active' => true]);
        $this->audit->record($request->user(), 'created', 'Picklist', "{$list->title()}: {$label}", [], ['code' => $code, 'label' => $label]);

        return back()->with('status', "“{$label}” added to {$list->title()}.");
    }

    public function updateValue(Request $request, int $lookup): RedirectResponse
    {
        $l = Lookup::findOrFail($lookup);
        $list = LookupList::from($l->list);
        $data = $request->validate(['label' => ['required', 'string', 'max:100'], 'sort' => ['required', 'integer', 'min:0', 'max:9999'], 'active' => ['required', 'boolean']]);
        if (! $data['active'] && in_array($l->code, $list->lockedCodes(), true)) {
            return back()->withErrors(['active' => "“{$l->label}” is used by the CRM's own rules and cannot be retired; rename it instead."]);
        }
        $before = $l->only(['label', 'sort', 'active']);
        $l->update(['label' => trim($data['label']), 'sort' => $data['sort'], 'active' => (bool) $data['active']]);
        $action = $before['active'] && ! $l->active ? 'retired' : (! $before['active'] && $l->active ? 'restored' : 'changed');
        $this->audit->record($request->user(), $action, 'Picklist', "{$list->title()}: {$l->label}", $before, $l->only(['label', 'sort', 'active']));

        return back()->with('status', ucfirst($action).": {$l->label}.".($action === 'retired' ? ' Records that use it keep it; it is no longer offered.' : ''));
    }

    public function audit(Request $request): Response
    {
        $admin = $request->user();
        $kind = (string) $request->query('kind', '');
        $who = $request->integer('who') ?: null;
        $page = AuditLog::where('company', $admin->company)->when($kind !== '', fn ($b) => $b->where('kind', $kind))->when($who, fn ($b) => $b->where('user_id', $who))
            ->with('user:id,name')->orderByDesc('id')->paginate(50)->withQueryString();

        return Inertia::render('Admin/Audit', [
            ...$this->frame('audit', $admin),
            'rows' => collect($page->items())->map(fn (AuditLog $a) => ['id' => $a->id, 'when' => $a->created_at->format('d M Y, H:i'), 'who' => $a->user?->name ?? 'System',
                'action' => $a->action, 'kind' => $a->kind, 'target' => $a->target_label, 'detail' => AuditDiff::summary($a->old ?? [], $a->new ?? [])]),
            'pages' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'filters' => ['kind' => $kind, 'who' => $who],
            'kinds' => AuditLog::where('company', $admin->company)->distinct()->orderBy('kind')->pluck('kind'),
            'people' => User::whereIn('id', AuditLog::where('company', $admin->company)->select('user_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * The header tiles and tabs every Admin page shows (spec: users, hospitals and unverified,
     * doctors and consent %, last SAP sync, audit entries).
     *
     * @return array<string, mixed>
     */
    private function frame(string $tab, User $admin): array
    {
        $hospitals = Account::where('company', $admin->company)->count();
        $unverified = Account::where('company', $admin->company)->whereNull('sap_card_code')->whereNull('verified_at')->count();
        $doctors = Doctor::where('company', $admin->company)->count();
        $consenting = Doctor::where('company', $admin->company)->whereHas('consents', fn ($c) => $c->where('granted', true))->count();
        $sync = DB::table('sap_sync_state')->orderByDesc('ran_at')->first(['name', 'ran_at', 'last_error']);
        $errors = DB::table('sap_sync_state')->whereNotNull('last_error')->count();

        return [
            'tab' => $tab,
            'tiles' => [
                ['label' => 'Users', 'value' => User::where('company', $admin->company)->where('active', true)->count(), 'sub' => User::where('company', $admin->company)->where('active', false)->count().' switched off'],
                ['label' => 'Hospitals', 'value' => $hospitals, 'sub' => "{$unverified} not verified"],
                ['label' => 'Doctors', 'value' => $doctors, 'sub' => ($doctors ? round(100 * $consenting / $doctors) : 0).'% with consent'],
                ['label' => 'Last SAP sync', 'value' => $sync?->ran_at ? Carbon::parse($sync->ran_at)->format('d M, H:i') : 'never', 'sub' => $errors ? "{$errors} with errors" : 'no errors', 'bad' => $errors > 0],
                ['label' => 'Audit entries', 'value' => AuditLog::where('company', $admin->company)->where('created_at', '>=', now()->subDays(30))->count(), 'sub' => 'last 30 days'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function userData(Request $request, ?User $u = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($u?->id)],
            'mobile' => ['required', 'string', 'max:20'],
            'role' => ['required', Rule::enum(Role::class)],
            'manager_id' => ['nullable', 'integer'],
            'sap_slp_code' => ['nullable', 'integer', 'min:1'],
            'dealer_card_code' => ['nullable', 'string', 'max:15'],
            'regions' => ['array'], 'regions.*' => ['integer'],
            'clusters' => ['array'], 'clusters.*' => ['integer'],
            'active' => ['sometimes', 'boolean'],
        ], ['email.unique' => 'Another user has this email.']);
    }
}
