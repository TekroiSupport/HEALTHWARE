<?php

namespace App\Services;

use App\Domain\Activities\ActivityRules;
use App\Domain\FollowUps\FollowUpRules;
use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Opportunities\Stage;
use App\Domain\Quotations\QuoteWorkflow;
use App\Domain\Visits\VisitPlanRules;
use App\Domain\Visits\VisitRules;
use App\Http\Controllers\ActivityController;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Doctor;
use App\Models\FollowUpDraft;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Models\VisitPlan;

/**
 * What the field app keeps on the phone (docs/SPEC.md section 14, "Offline"): today's plan and
 * tomorrow's, the overdue follow-ups, Account 360 for the accounts planned, the user's accounts
 * for an unplanned visit, and the dropdowns. Only what the user may see.
 */
final class FieldPack
{
    /** Types checked in on the spot. */
    public const VISIT_TYPES = ['SITE_VISIT', 'DEMO'];

    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $today = now()->startOfDay();
        $labels = ActivityController::labels();
        $with = ['account:id,name,city', 'doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'opportunity:id,title'];

        $plan = Activity::where('owner_id', $user->id)
            ->where(fn ($q) => $q->whereBetween('starts_at', [$today, $today->copy()->endOfDay()])
                ->orWhere(fn ($q) => $q->where('status', ActivityRules::PLANNED)->whereBetween('starts_at', [$today->copy()->addDay(), $today->copy()->addDay()->endOfDay()])))
            ->whereIn('status', [ActivityRules::PLANNED, ActivityRules::COMPLETED])
            ->with($with)->orderBy('starts_at')->limit(100)->get();
        $overdue = Activity::where('owner_id', $user->id)->where('status', ActivityRules::PLANNED)->where('starts_at', '<', $today)
            ->with($with)->orderByDesc('starts_at')->limit(20)->get();

        $accountIds = $plan->pluck('account_id')->filter()->unique()->values();

        return [
            'userId' => $user->id,
            'generatedAt' => now()->toIso8601String(),
            'today' => $today->toDateString(),
            'activities' => $plan->map(fn (Activity $a) => $this->row($a, $labels))->values()->all(),
            'overdue' => $overdue->map(fn (Activity $a) => $this->row($a, $labels))->values()->all(),
            'accounts360' => $this->accounts360($user, $accountIds->all(), $labels),
            'myAccounts' => Account::query()->visibleTo($user)->orderBy('accounts.name')->limit(2000)
                ->get(['accounts.id', 'accounts.name', 'accounts.city'])->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'city' => $a->city])->all(),
            'waiting' => $this->waiting($user),
            'options' => [
                'outcomes' => Lookup::options(LookupList::CallOutcome),
                'nextActions' => Lookup::options(LookupList::NextAction),
                'reasons' => Lookup::options(LookupList::UnplannedVisitReason),
                'maxAccuracy' => VisitRules::MAX_ACCURACY_M,
                // the new lead form, offline (section 7.1)
                'lead' => $user->role->maySell() && $user->role !== Role::Dealer ? [
                    'products' => Lookup::options(LookupList::ProductCategory), 'sources' => Lookup::options(LookupList::LeadSource),
                    'specialties' => Lookup::options(LookupList::Specialty), 'roles' => Lookup::options(LookupList::ContactRole),
                ] : null,
            ],
        ];
    }

    /**
     * What waits for this user to decide (prototype "Approvals waiting"): quotations to approve,
     * and the week plans of their team. The plans are kept in full so they can be decided offline.
     *
     * @return array{quotes: int, plans: list<array<string, mixed>>}
     */
    public function waiting(User $user): array
    {
        if (! $user->role->maySell()) {
            return ['quotes' => 0, 'plans' => [], 'followUps' => 0];
        }
        $approvals = app(QuoteApprovals::class);
        $quotes = QuoteVersion::query()->visibleTo($user)->where('status', QuoteWorkflow::PENDING)->with('opportunity:id,owner_id')
            ->limit(200)->get()->filter(fn (QuoteVersion $v) => $approvals->mayDecide($user, $v))->count();

        $plans = VisitPlan::query()->visibleTo($user)->where('status', VisitPlanRules::SUBMITTED)->where('owner_id', '!=', $user->id)
            ->with(['owner:id,name,manager_id', 'visits' => fn ($q) => $q->with('account:id,name,cluster_id', 'account.cluster:id,name')->orderBy('starts_at')])
            ->orderBy('week_start')->limit(20)->get()
            ->filter(fn (VisitPlan $p) => Visits::isApprover($user, $p))
            ->map(fn (VisitPlan $p) => [
                'id' => $p->id,
                'owner' => $p->owner->name,
                'week' => 'Week of '.$p->week_start->format('j M'),
                'visits' => $p->visits->count(),
                'submittedAt' => $p->submitted_at?->format('D j M, H:i'),
                'late' => ! VisitPlanRules::beforeWeek($p->submitted_at?->format('Y-m-d H:i:s'), $p->week_start->toDateString()),
                'days' => $p->visits->groupBy(fn (Activity $a) => $a->starts_at->format('D j M'))
                    ->map(fn ($g, $day) => ['day' => $day, 'clusters' => $g->map(fn ($a) => $a->account?->cluster?->name)->filter()->unique()->values()->all(),
                        'visits' => $g->map(fn (Activity $a) => ['time' => $a->starts_at->format('H:i'), 'account' => $a->account?->name, 'purpose' => $a->subject])->values()->all()])
                    ->values()->all(),
            ])->values()->all();

        // follow-ups drafted for this person (section 14)
        $followUps = FollowUpDraft::where('owner_id', $user->id)->where('status', FollowUpRules::PENDING)->count();

        return ['quotes' => $quotes, 'plans' => $plans, 'followUps' => $followUps];
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     * @return array<string, mixed>
     */
    private function row(Activity $a, array $labels): array
    {
        return [
            'id' => $a->id,
            'type' => $labels['type'][$a->type] ?? $a->type,
            'subject' => $a->subject,
            'about' => $a->about(),
            'accountId' => $a->account_id,
            'date' => $a->starts_at->toDateString(),
            'dateLabel' => $a->starts_at->format('D j M'),
            'time' => $a->starts_at->format('H:i'),
            'status' => $a->status,
            'isVisit' => in_array($a->type, self::VISIT_TYPES, true),
            'inPlan' => $a->visit_plan_id !== null,
            'checkedInAt' => $a->checked_in_at?->format('H:i'),
            'outcome' => $labels['outcome'][$a->outcome] ?? $a->outcome,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, array<string, string>>  $labels
     * @return array<int, array<string, mixed>>
     */
    private function accounts360(User $user, array $ids, array $labels): array
    {
        if ($ids === []) {
            return [];
        }
        $specialty = array_column(Lookup::options(LookupList::Specialty), 'label', 'code');
        $classification = array_column(Lookup::options(LookupList::AccountClassification), 'label', 'code');
        $accounts = Account::query()->visibleTo($user)->whereIn('accounts.id', $ids)->with('cluster:id,name')->limit(100)->get();
        $doctors = Doctor::query()->visibleTo($user)->whereHas('accounts', fn ($q) => $q->whereIn('accounts.id', $ids))
            ->with(['accounts' => fn ($q) => $q->whereIn('accounts.id', $ids)->select('accounts.id')])->limit(500)->get(['doctors.id', 'doctors.name', 'doctors.specialty', 'doctors.mobile']);
        $opps = Opportunity::query()->visibleTo($user)->whereIn('account_id', $ids)
            ->whereIn('stage', array_map(fn (Stage $s) => $s->value, [...Stage::open(), ...Stage::openRobotic()]))
            ->orderByDesc('expected_value')->limit(300)->get(['opportunities.id', 'account_id', 'title', 'stage', 'expected_value']);
        $recent = Activity::query()->visibleTo($user)->whereIn('activities.account_id', $ids)->where('status', ActivityRules::COMPLETED)
            ->with('owner:id,name')->orderByDesc('completed_at')->limit(300)->get();

        $out = [];
        foreach ($accounts as $a) {
            $out[$a->id] = [
                'id' => $a->id,
                'name' => $a->name,
                'address' => trim(implode(', ', array_filter([$a->address, $a->area, $a->city]))),
                'cluster' => $a->cluster?->name,
                'classification' => $classification[$a->classification] ?? $a->classification,
                'doctors' => $doctors->filter(fn (Doctor $d) => $d->accounts->contains('id', $a->id))->take(30)
                    ->map(fn (Doctor $d) => ['name' => $d->name, 'specialty' => $specialty[$d->specialty] ?? $d->specialty, 'mobile' => MobileNumber::display($d->mobile), 'tel' => $d->mobile])->values()->all(),
                'opportunities' => $opps->where('account_id', $a->id)->take(10)
                    ->map(fn (Opportunity $o) => ['id' => $o->id, 'title' => $o->title, 'stage' => $o->stage->value.' '.$o->stage->label(), 'value' => (float) $o->expected_value])->values()->all(),
                'recent' => $recent->where('account_id', $a->id)->take(5)
                    ->map(fn (Activity $r) => ['date' => $r->completed_at?->format('j M') ?? $r->starts_at->format('j M'), 'what' => $labels['type'][$r->type] ?? $r->type,
                        'subject' => $r->subject, 'outcome' => $labels['outcome'][$r->outcome] ?? $r->outcome, 'by' => $r->owner?->name])->values()->all(),
            ];
        }

        return $out;
    }
}
