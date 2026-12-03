<?php

namespace App\Http\Controllers;

use App\Domain\Activities\ActivityRules;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Visits\VisitRules;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\User;
use App\Services\Activities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Activities: week calendar and list, plan, complete, reschedule, cancel (docs/SPEC.md section 14).
 */
class ActivityController extends Controller
{
    public function __construct(private readonly Activities $activities) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $weekStart = Carbon::parse($request->query('week', now()->toDateString()))->startOfWeek(Carbon::MONDAY)->startOfDay();
        $mine = $request->query('who', 'mine') !== 'team';
        $labels = $this->labels();

        $items = Activity::query()->visibleTo($user)
            ->when($mine, fn (Builder $q) => $q->where('owner_id', $user->id))
            ->whereBetween('starts_at', [$weekStart, $weekStart->copy()->addDays(7)])
            ->whereIn('status', [ActivityRules::PLANNED, ActivityRules::COMPLETED])
            ->with(['owner:id,name', 'doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'account:id,name', 'opportunity:id,title'])
            ->orderBy('starts_at')->limit(500)->get();

        $overdue = Activity::query()->visibleTo($user)
            ->where('owner_id', $user->id)
            ->where('status', ActivityRules::PLANNED)
            ->where('starts_at', '<', now())
            ->with(['doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'account:id,name', 'opportunity:id,title'])
            ->orderBy('starts_at')->limit(50)->get();

        $days = [];
        for ($d = 0; $d < 7; $d++) {
            $day = $weekStart->copy()->addDays($d);
            $days[] = [
                'date' => $day->toDateString(),
                'label' => $day->format('D j M'),
                'today' => $day->isToday(),
                'items' => $items->filter(fn (Activity $a) => $a->starts_at->isSameDay($day))->values()->map(fn ($a) => $this->row($a, $labels)),
            ];
        }

        return Inertia::render('Activities/Index', [
            'days' => $days,
            'overdue' => $overdue->map(fn ($a) => $this->row($a, $labels)),
            'week' => ['start' => $weekStart->toDateString(), 'prev' => $weekStart->copy()->subWeek()->toDateString(), 'next' => $weekStart->copy()->addWeek()->toDateString(), 'label' => $weekStart->format('j M').' – '.$weekStart->copy()->addDays(6)->format('j M Y')],
            'who' => $mine ? 'mine' : 'team',
            'canSeeTeam' => $user->dataScope()->isEverything() || count($user->dataScope()->ownerIds) > 1,
            'planned' => (int) $items->where('status', ActivityRules::PLANNED)->count(),
            'done' => (int) $items->where('status', ActivityRules::COMPLETED)->count(),
        ]);
    }

    public function show(Request $request, int $activity): Response
    {
        $a = $this->visible($request, $activity)->load(['owner:id,name', 'doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'account:id,name', 'opportunity:id,title']);
        $labels = $this->labels();

        return Inertia::render('Activities/Show', [
            'activity' => [
                ...$this->row($a, $labels),
                'remarks' => $a->remarks,
                'outcome' => $labels['outcome'][$a->outcome] ?? $a->outcome,
                'nextAction' => $labels['next'][$a->next_action] ?? $a->next_action,
                'followUpOn' => $a->follow_up_on?->format('d M Y'),
                'followUpActivityId' => $a->follow_up_activity_id,
                'rescheduledToId' => $a->rescheduled_to_id,
                'completedAt' => $a->completed_at?->format('d M Y, H:i'),
                'checkedIn' => $a->checked_in_at ? $a->checked_in_at->format('d M Y, H:i').' · '.($a->check_in_method === VisitRules::GPS ? 'location to '.$a->check_in_accuracy_m.' m' : 'no location: '.$a->check_in_note) : null,
                'inPlan' => $a->visit_plan_id !== null,
                'links' => array_filter([
                    'lead' => $a->lead ? ['id' => $a->lead->id, 'name' => $a->lead->contact_name] : null,
                    'opportunity' => $a->opportunity ? ['id' => $a->opportunity->id, 'name' => $a->opportunity->title] : null,
                    'account' => $a->account ? ['id' => $a->account->id, 'name' => $a->account->name] : null,
                    'doctor' => $a->doctor ? ['id' => $a->doctor->id, 'name' => $a->doctor->name] : null,
                ]),
            ],
            'options' => $this->options(),
            'canWork' => $this->mayWork($request->user(), $a) && $a->status === ActivityRules::PLANNED,
            // a visit or demo is checked in on the spot by its owner, on its day (section 14)
            'canCheckIn' => $a->owner_id === $request->user()->id && $request->user()->role->maySell() && in_array($a->type, ['SITE_VISIT', 'DEMO'], true)
                && $a->status === ActivityRules::PLANNED && $a->checked_in_at === null && $a->starts_at->isToday(),
            'maxAccuracy' => VisitRules::MAX_ACCURACY_M,
        ]);
    }

    /**
     * Plan an activity, usually from a lead, opportunity, account or doctor page.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Lookup::rule(LookupList::ActivityType)],
            'subject' => ['required', 'string', 'max:150'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:'.now()->subDay()->format('Y-m-d H:i')],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:720'],
            'lead_id' => ['nullable', 'integer'],
            'opportunity_id' => ['nullable', 'integer'],
            'account_id' => ['nullable', 'integer'],
            'doctor_id' => ['nullable', 'integer'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        // every link must be something the user may see
        foreach (['lead_id' => Lead::class, 'opportunity_id' => Opportunity::class, 'account_id' => Account::class, 'doctor_id' => Doctor::class] as $key => $model) {
            if (! empty($data[$key])) {
                abort_unless($model::query()->visibleTo($user)->whereKey($data[$key])->exists(), 404);
            }
        }

        $data['starts_at'] = str_replace('T', ' ', $data['starts_at']).':00';
        $this->activities->plan($user, $data);

        return back()->with('status', 'Activity planned.');
    }

    public function complete(Request $request, int $activity): RedirectResponse
    {
        $a = $this->visible($request, $activity);
        abort_unless($this->mayWork($request->user(), $a), 403);
        $data = $request->validate([
            'outcome' => ['nullable', Lookup::rule(LookupList::CallOutcome)],
            'next_action' => ['nullable', Lookup::rule(LookupList::NextAction)],
            'follow_up_on' => ['nullable', 'date_format:Y-m-d'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $followUp = $this->activities->complete($request->user(), $a, $data);

        return back()->with('status', $followUp ? 'Done. The follow-up is planned for '.$followUp->starts_at->format('D j M').'.' : 'Done.');
    }

    public function reschedule(Request $request, int $activity): RedirectResponse
    {
        $a = $this->visible($request, $activity);
        abort_unless($this->mayWork($request->user(), $a), 403);
        $data = $request->validate(['starts_at' => ['required', 'date_format:Y-m-d\TH:i'], 'reason' => ['nullable', 'string', 'max:250']]);

        $new = $this->activities->reschedule($request->user(), $a, str_replace('T', ' ', $data['starts_at']), $data['reason'] ?? null);

        return redirect()->route('activities.show', $new)->with('status', 'Rescheduled to '.$new->starts_at->format('D j M, H:i').'.');
    }

    public function cancel(Request $request, int $activity): RedirectResponse
    {
        $a = $this->visible($request, $activity);
        abort_unless($this->mayWork($request->user(), $a), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:250']], ['reason.required' => 'Say why it is cancelled.']);

        $this->activities->cancel($request->user(), $a, $data['reason']);

        return back()->with('status', 'Cancelled.');
    }

    /**
     * The owner works their activity; their RM or the NSM may too.
     */
    private function mayWork(User $user, Activity $a): bool
    {
        if (! $user->role->maySell()) {
            return false;
        }

        return $a->owner_id === $user->id
            || (in_array($user->role, [Role::Rm, Role::Nsm], true) && $user->dataScope()->allowsOwner($a->owner_id));
    }

    private function visible(Request $request, int $id): Activity
    {
        return Activity::query()->visibleTo($request->user())->findOrFail($id);
    }

    /**
     * Recent and planned activities of one lead, opportunity, account or doctor, for its page.
     *
     * @param  'lead_id'|'opportunity_id'|'account_id'|'doctor_id'  $column
     * @return array{items: Collection<int, array<string, mixed>>, options: array<string, mixed>, link: array<string, int>}
     */
    public static function panel(User $user, string $column, int $id): array
    {
        $labels = self::labels();

        return [
            'items' => Activity::query()->visibleTo($user)->where($column, $id)
                ->with(['owner:id,name', 'doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'account:id,name', 'opportunity:id,title'])
                ->orderByRaw("CASE WHEN status = 'PLANNED' THEN 0 ELSE 1 END")->orderByDesc('starts_at')->limit(30)->get()
                ->map(fn (Activity $a) => self::row($a, $labels)),
            'options' => self::options(),
            'link' => [$column => $id],
            'canPlan' => (bool) $user->role?->maySell(),
        ];
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     * @return array<string, mixed>
     */
    public static function row(Activity $a, array $labels): array
    {
        return [
            'id' => $a->id,
            'type' => $labels['type'][$a->type] ?? $a->type,
            'typeCode' => $a->type,
            'subject' => $a->subject,
            'about' => $a->about(),
            'time' => $a->starts_at->format('H:i'),
            'date' => $a->starts_at->format('D j M'),
            'startsAt' => $a->starts_at->format('Y-m-d\TH:i'),
            'status' => $a->status,
            'statusLabel' => $a->statusLabel(),
            'overdue' => $a->isOverdue(),
            'owner' => $a->owner?->name,
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function labels(): array
    {
        $map = fn (LookupList $l) => array_column(Lookup::options($l), 'label', 'code');

        return [
            'type' => $map(LookupList::ActivityType),
            'outcome' => $map(LookupList::CallOutcome),
            'next' => $map(LookupList::NextAction),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return [
            'types' => Lookup::options(LookupList::ActivityType),
            'outcomes' => Lookup::options(LookupList::CallOutcome),
            'nextActions' => Lookup::options(LookupList::NextAction),
        ];
    }
}
