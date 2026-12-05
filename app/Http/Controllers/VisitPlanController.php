<?php

namespace App\Http\Controllers;

use App\Domain\Activities\ActivityRules;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Visits\VisitPlanRules;
use App\Domain\Visits\VisitRules;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Lookup;
use App\Models\User;
use App\Models\VisitPlan;
use App\Services\Visits;
use App\Support\Like;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Visit plans: the week plan, its approval, visit check-in and unplanned visits
 * (docs/SPEC.md sections 14 and 23.7, decision D12).
 */
class VisitPlanController extends Controller
{
    public function __construct(private readonly Visits $visits) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $weekStart = VisitPlanRules::weekStart(Carbon::parse($request->query('week', now()->toDateString()))->toDateString());
        $weekEnd = Carbon::parse($weekStart)->addDays(6)->toDateString();
        $mayPlan = Visits::mayPlan($user);

        $mine = null;
        if ($mayPlan) {
            $plan = $this->visits->find($user, $weekStart);
            $planned = $plan ? $this->visitsOf($plan) : new Collection;
            $unplanned = Activity::where('owner_id', $user->id)->whereNull('visit_plan_id')->whereNotNull('unplanned_reason')
                ->whereBetween('starts_at', [$weekStart.' 00:00:00', $weekEnd.' 23:59:59'])
                ->with(['account:id,name,cluster_id', 'account.cluster:id,name'])->orderBy('starts_at')->limit(200)->get();
            $mine = [
                'plan' => $plan ? $this->planHeader($plan) : null,
                'editable' => $plan === null || VisitPlanRules::editable($plan->status),
                'approver' => $user->manager_id ? User::whereKey($user->manager_id)->value('name') : 'the NSM',
                'days' => $this->days($weekStart, $planned, $user, $plan === null || VisitPlanRules::editable($plan->status)),
                'unplanned' => $unplanned->map(fn (Activity $a) => $this->visitRow($a, $user, false))->values(),
                'summary' => $this->summary($planned, $unplanned, $plan),
            ];
        }

        return Inertia::render('VisitPlans/Index', [
            'week' => $this->weekNav($weekStart),
            'mayPlan' => $mayPlan,
            'mine' => $mine,
            'team' => $this->team($user, $weekStart),
            'options' => $this->options($user),
            'base' => $request->route()?->getName() === 'clinical-visit-plans.index' ? '/clinical/visit-plans' : '/visit-plans',
        ]);
    }

    public function show(Request $request, int $plan): Response
    {
        $user = $request->user();
        $p = VisitPlan::query()->visibleTo($user)->with(['owner:id,name,manager_id', 'decider:id,name'])->findOrFail($plan);
        $visits = $this->visitsOf($p);
        $weekStart = $p->week_start->toDateString();
        $unplanned = Activity::where('owner_id', $p->owner_id)->whereNull('visit_plan_id')->whereNotNull('unplanned_reason')
            ->whereBetween('starts_at', [$weekStart.' 00:00:00', Carbon::parse($weekStart)->addDays(6)->toDateString().' 23:59:59'])
            ->with(['account:id,name,cluster_id', 'account.cluster:id,name'])->orderBy('starts_at')->limit(200)->get();

        $coverage = $visits->groupBy(fn (Activity $a) => $a->account?->cluster?->name ?? '—')
            ->map(fn ($g, $name) => ['cluster' => $name, 'visits' => $g->count()])->sortByDesc('visits')->values();

        return Inertia::render('VisitPlans/Show', [
            'plan' => [...$this->planHeader($p), 'owner' => $p->owner->name, 'weekLabel' => 'Week of '.$p->week_start->format('j M Y')],
            'coverage' => $coverage,
            'days' => $this->days($weekStart, $visits, $user, VisitPlanRules::editable($p->status)),
            'unplanned' => $unplanned->map(fn (Activity $a) => $this->visitRow($a, $user, false))->values(),
            'summary' => $this->summary($visits, $unplanned, $p),
            'canDecide' => $user->role->maySell() && $p->status === VisitPlanRules::SUBMITTED && Visits::isApprover($user, $p),
        ]);
    }

    /**
     * Accounts the user may see, by name, for the plan's account picker.
     */
    public function accounts(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $rows = Account::query()->visibleTo($request->user())
            ->where('accounts.name', 'like', Like::contains($q))
            ->with('cluster:id,name')->orderBy('accounts.name')->limit(20)->get(['accounts.id', 'accounts.name', 'accounts.city', 'accounts.cluster_id']);

        return response()->json($rows->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'sub' => trim(($a->city ?? '').' · '.($a->cluster?->name ?? ''), ' ·')])->values());
    }

    public function add(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Visits::mayPlan($user), 403);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['nullable', 'date_format:H:i'],
            'account_id' => ['required', 'integer'],
            'purpose' => ['required', Lookup::rule(Visits::purposes($user))],
        ], ['account_id.required' => 'Choose the hospital or clinic.', 'purpose.required' => 'Choose the purpose.']);
        abort_unless(Account::query()->visibleTo($user)->whereKey($data['account_id'])->exists(), 404);

        $labels = array_column(Lookup::options(Visits::purposes($user)), 'label', 'code');
        $this->visits->addVisit($user, [...$data, 'purpose_label' => $labels[$data['purpose']] ?? $data['purpose']]);

        return back()->with('status', 'Visit added to the plan.');
    }

    public function remove(Request $request, int $activity): RedirectResponse
    {
        $a = Activity::where('owner_id', $request->user()->id)->whereNotNull('visit_plan_id')->findOrFail($activity);
        $this->visits->removeVisit($request->user(), $a);

        return back()->with('status', 'Visit taken out of the plan.');
    }

    public function submit(Request $request, int $plan): RedirectResponse
    {
        $p = VisitPlan::where('owner_id', $request->user()->id)->findOrFail($plan);
        $this->visits->submit($request->user(), $p);

        return back()->with('status', 'Plan submitted for approval.');
    }

    public function decide(Request $request, int $plan): RedirectResponse
    {
        $p = VisitPlan::query()->visibleTo($request->user())->findOrFail($plan);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500']]);
        $this->visits->decide($request->user(), $p, (bool) $data['approve'], $data['reason'] ?? null);

        return back()->with('status', $data['approve'] ? 'Plan approved.' : 'Plan returned.');
    }

    public function checkIn(Request $request, int $activity): RedirectResponse
    {
        $a = Activity::where('owner_id', $request->user()->id)->findOrFail($activity);
        $this->visits->checkIn($request->user(), $a, $this->fix($request));

        return back()->with('status', 'Checked in at '.now()->format('H:i').'.');
    }

    public function unplanned(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Visits::mayPlan($user), 403);
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'reason' => ['required', Lookup::rule(LookupList::UnplannedVisitReason)],
        ], ['account_id.required' => 'Choose the hospital or clinic.', 'reason.required' => 'Choose why the visit was not planned.']);
        abort_unless(Account::query()->visibleTo($user)->whereKey($data['account_id'])->exists(), 404);

        $labels = array_column(Lookup::options(LookupList::UnplannedVisitReason), 'label', 'code');
        $visit = $this->visits->unplanned($user, [...$data, ...$this->fix($request), 'purpose' => 'Unplanned visit · '.($labels[$data['reason']] ?? $data['reason'])]);

        return redirect()->route('activities.show', $visit)->with('status', 'Checked in at '.now()->format('H:i').'. Log the outcome when you are done.');
    }

    /**
     * @return array{method: string|null, lat: mixed, lng: mixed, accuracy: mixed, note: string|null}
     */
    private function fix(Request $request): array
    {
        $data = $request->validate([
            'method' => ['required', 'in:'.VisitRules::GPS.','.VisitRules::NO_FIX],
            'lat' => ['nullable', 'numeric'],
            'lng' => ['nullable', 'numeric'],
            'accuracy' => ['nullable', 'numeric'],
            'note' => ['nullable', 'string', 'max:250'],
        ], ['method.required' => 'Check in with the location, or without it and a reason.']);

        return ['method' => $data['method'], 'lat' => $data['lat'] ?? null, 'lng' => $data['lng'] ?? null, 'accuracy' => $data['accuracy'] ?? null, 'note' => $data['note'] ?? null];
    }

    /**
     * @return Collection<int, Activity>
     */
    private function visitsOf(VisitPlan $plan): Collection
    {
        return $plan->visits()->with(['account:id,name,cluster_id', 'account.cluster:id,name'])->orderBy('starts_at')->limit(300)->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function planHeader(VisitPlan $p): array
    {
        $week = $p->week_start->toDateString();

        return [
            'id' => $p->id,
            'status' => $p->status,
            'statusLabel' => VisitPlanRules::label($p->status),
            'submittedAt' => $p->submitted_at?->format('D j M, H:i'),
            'submittedLate' => $p->submitted_at !== null && ! VisitPlanRules::beforeWeek($p->submitted_at->format('Y-m-d H:i:s'), $week),
            'decidedAt' => $p->decided_at?->format('D j M, H:i'),
            'decidedLate' => $p->status === VisitPlanRules::APPROVED && ! VisitPlanRules::beforeWeek($p->decided_at?->format('Y-m-d H:i:s'), $week),
            'decidedBy' => $p->decided_by ? User::whereKey($p->decided_by)->value('name') : null,
            'returnReason' => $p->return_reason,
        ];
    }

    /**
     * @param  Collection<int, Activity>  $visits
     * @return list<array<string, mixed>>
     */
    private function days(string $weekStart, Collection $visits, User $viewer, bool $editable): array
    {
        return array_map(function (array $d) use ($visits, $viewer, $editable) {
            $day = $visits->filter(fn (Activity $a) => $a->starts_at->toDateString() === $d['date'])->values();

            return [...$d,
                'past' => $d['date'] < now()->toDateString(),
                'clusters' => $day->map(fn (Activity $a) => $a->account?->cluster?->name)->filter()->unique()->values(),
                'visits' => $day->map(fn (Activity $a) => $this->visitRow($a, $viewer, $editable))->all(),
            ];
        }, Visits::days($weekStart));
    }

    /**
     * @return array<string, mixed>
     */
    private function visitRow(Activity $a, User $viewer, bool $editable): array
    {
        $mine = $a->owner_id === $viewer->id;
        $today = $a->starts_at->toDateString() === now()->toDateString();
        $state = match (true) {
            $a->status === ActivityRules::COMPLETED => 'Done',
            $a->checked_in_at !== null => 'Checked in '.$a->checked_in_at->format('H:i'),
            $a->status === ActivityRules::CANCELLED => 'Cancelled',
            $a->status === ActivityRules::RESCHEDULED => 'Rescheduled',
            $a->starts_at->toDateString() < now()->toDateString() => 'Missed',
            default => 'Planned',
        };

        return [
            'id' => $a->id,
            'time' => $a->starts_at->format('H:i'),
            'date' => $a->starts_at->format('D j M'),
            'account' => $a->account?->name,
            'accountId' => $a->account_id,
            'cluster' => $a->account?->cluster?->name,
            'purpose' => $a->subject,
            'state' => $state,
            'tone' => match ($state) {
                'Done' => 'good', 'Missed', 'Cancelled' => 'bad', 'Planned', 'Rescheduled' => 'plain', default => 'brand',
            },
            'checkIn' => $a->checked_in_at ? match ($a->check_in_method) {
                VisitRules::GPS => 'GPS · '.$a->check_in_accuracy_m.' m',
                default => ucfirst(VisitRules::checkInLabel($a->check_in_method, $a->check_in_accuracy_m, $a->check_in_note)),
            } : null,
            'canCheckIn' => $mine && $today && $a->status === ActivityRules::PLANNED && $a->checked_in_at === null,
            'canRemove' => $mine && $editable && $a->visit_plan_id !== null && $a->status === ActivityRules::PLANNED && $a->checked_in_at === null,
        ];
    }

    /**
     * @param  Collection<int, Activity>  $planned
     * @param  Collection<int, Activity>  $unplanned
     * @return array<string, mixed>
     */
    private function summary(Collection $planned, Collection $unplanned, ?VisitPlan $plan): array
    {
        $rows = [...$planned->map(fn (Activity $a) => ['planned' => true, 'status' => $a->status, 'checked_in' => $a->checked_in_at !== null, 'date' => $a->starts_at->toDateString()])->all(),
            ...$unplanned->map(fn (Activity $a) => ['planned' => false, 'status' => $a->status, 'checked_in' => $a->checked_in_at !== null, 'date' => $a->starts_at->toDateString()])->all()];

        return [...VisitRules::planVsActual($rows, now()->toDateString()), 'approved' => $plan?->status === VisitPlanRules::APPROVED];
    }

    /**
     * The team's plans for the week, for the RM and the NSM: each person and where their plan stands.
     *
     * @return list<array<string, mixed>>|null
     */
    private function team(User $user, string $weekStart): ?array
    {
        if (! in_array($user->role, [Role::Rm, Role::Nsm], true)) {
            return null;
        }
        $scope = $user->dataScope();
        $people = User::where('company', $user->company)->whereIn('role', [Role::Exec, Role::Rm, Role::ClinicalApps])->where('id', '!=', $user->id)
            ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('id', $scope->ownerIds))
            ->orderBy('name')->limit(300)->get(['id', 'name', 'role', 'manager_id']);
        $plans = VisitPlan::whereIn('owner_id', $people->pluck('id'))->whereDate('week_start', $weekStart)->withCount('visits')->get()->keyBy('owner_id');

        return $people->map(function (User $u) use ($plans, $user, $weekStart) {
            $p = $plans->get($u->id);

            return [
                'owner' => $u->name,
                'planId' => $p?->id,
                'status' => $p?->status,
                'statusLabel' => $p ? VisitPlanRules::label($p->status) : 'No plan',
                'visits' => (int) ($p?->visits_count ?? 0),
                'submittedAt' => $p?->submitted_at?->format('D j M, H:i'),
                'late' => $p?->submitted_at !== null && ! VisitPlanRules::beforeWeek($p->submitted_at->format('Y-m-d H:i:s'), $weekStart),
                'toDecide' => $p?->status === VisitPlanRules::SUBMITTED && VisitPlanRules::isApprover($user->id, $user->role === Role::Nsm, $u->id, $u->manager_id),
            ];
        })->sortByDesc('toDecide')->values()->all();
    }

    /**
     * @return array<string, string>
     */
    private function weekNav(string $weekStart): array
    {
        $s = Carbon::parse($weekStart);

        return [
            'start' => $weekStart,
            'label' => $s->format('j M').' – '.$s->copy()->addDays(VisitPlanRules::DAYS - 1)->format('j M Y'),
            'prev' => $s->copy()->subWeek()->toDateString(),
            'next' => $s->copy()->addWeek()->toDateString(),
            'thisWeek' => VisitPlanRules::weekStart(now()->toDateString()),
            'today' => now()->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(User $user): array
    {
        return [
            'purposes' => Lookup::options(Visits::purposes($user)),
            'reasons' => Lookup::options(LookupList::UnplannedVisitReason),
            'maxAccuracy' => VisitRules::MAX_ACCURACY_M,
        ];
    }
}
