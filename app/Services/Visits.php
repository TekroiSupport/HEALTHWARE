<?php

namespace App\Services;

use App\Domain\Activities\ActivityRules;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Visits\VisitPlanRules;
use App\Domain\Visits\VisitRules;
use App\Models\Activity;
use App\Models\User;
use App\Models\VisitPlan;
use App\Notifications\VisitPlanUpdate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Week plans and visit check-in (docs/SPEC.md sections 14 and 23.7, decision D12).
 * A plan's visits are site-visit activities, so they are completed like any activity.
 */
final class Visits
{
    public const VISIT_TYPE = 'SITE_VISIT';

    public function __construct(private readonly Activities $activities) {}

    /**
     * Who plans their week: the Sales Execs, the RMs and the Clinical Apps engineers (who have
     * their own visit plans, section 23.7).
     */
    public static function mayPlan(User $user): bool
    {
        return in_array($user->role, [Role::Exec, Role::Rm, Role::ClinicalApps], true);
    }

    /** The purposes a person's visits have: clinical ones for Clinical Apps. */
    public static function purposes(User $user): LookupList
    {
        return $user->role === Role::ClinicalApps ? LookupList::ClinicalPurpose : LookupList::VisitPurpose;
    }

    public static function isApprover(User $user, VisitPlan $plan): bool
    {
        $plan->loadMissing('owner:id,manager_id');

        return VisitPlanRules::isApprover($user->id, $user->role === Role::Nsm, $plan->owner_id, $plan->owner?->manager_id);
    }

    /** The user's plan for a week, if they started one. */
    public function find(User $owner, string $weekStart): ?VisitPlan
    {
        return VisitPlan::where('owner_id', $owner->id)->whereDate('week_start', $weekStart)->first();
    }

    /**
     * Add a visit to the user's plan for the week of $data['date'], starting the plan if needed.
     *
     * @param  array{date: string, time?: string|null, account_id: int|null, opportunity_id?: int|null, purpose: string, purpose_label: string}  $data
     */
    public function addVisit(User $owner, array $data): Activity
    {
        $weekStart = VisitPlanRules::weekStart($data['date']);

        return DB::transaction(function () use ($owner, $data, $weekStart) {
            $plan = $this->find($owner, $weekStart)
                ?? VisitPlan::create(['company' => $owner->company, 'owner_id' => $owner->id, 'week_start' => $weekStart, 'status' => VisitPlanRules::DRAFT]);
            $plan = VisitPlan::whereKey($plan->id)->lockForUpdate()->first();

            $problems = VisitPlanRules::addProblems($plan->status, $weekStart, $data['date'], now()->toDateString(), ! empty($data['account_id']));
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }

            $visit = $this->activities->plan($owner, [
                'type' => self::VISIT_TYPE,
                'subject' => $data['purpose_label'],
                'starts_at' => $data['date'].' '.($data['time'] ?? '10:00').':00',
                'account_id' => $data['account_id'],
                'opportunity_id' => $data['opportunity_id'] ?? null,
            ]);
            $visit->update(['visit_plan_id' => $plan->id, 'visit_purpose' => $data['purpose']]);

            return $visit;
        });
    }

    /** Take a visit out of a plan that is still being edited. */
    public function removeVisit(User $owner, Activity $visit): void
    {
        DB::transaction(function () use ($owner, $visit) {
            $plan = VisitPlan::whereKey($visit->visit_plan_id)->lockForUpdate()->first();
            if ($plan === null || $plan->owner_id !== $owner->id || $visit->checked_in_at !== null || $visit->status !== ActivityRules::PLANNED) {
                throw ValidationException::withMessages(['plan' => 'This visit cannot be taken out of the plan.']);
            }
            if (! VisitPlanRules::editable($plan->status)) {
                throw ValidationException::withMessages(['plan' => 'The plan is '.strtolower(VisitPlanRules::label($plan->status)).'; it cannot be changed.']);
            }
            $visit->delete();
        });
    }

    public function submit(User $owner, VisitPlan $plan): void
    {
        DB::transaction(function () use ($owner, $plan) {
            $plan = VisitPlan::whereKey($plan->id)->lockForUpdate()->first();
            abort_unless($plan->owner_id === $owner->id, 403);
            $problems = VisitPlanRules::submitProblems($plan->status, $plan->visits()->count(), $plan->week_start->toDateString(), now()->toDateString());
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }
            $plan->update(['status' => VisitPlanRules::SUBMITTED, 'submitted_at' => now(), 'decided_by' => null, 'decided_at' => null]);
        });

        $plan->refresh();
        $approver = $owner->manager_id ? User::find($owner->manager_id) : User::where('role', Role::Nsm)->where('company', $owner->company)->first();
        $approver?->notify(new VisitPlanUpdate($plan->id, "{$owner->name}'s week plan to review",
            'Week of '.$plan->week_start->format('j M').' · '.$plan->visits()->count().' '.($plan->visits()->count() === 1 ? 'visit' : 'visits')));
    }

    public function decide(User $by, VisitPlan $plan, bool $approve, ?string $reason): void
    {
        DB::transaction(function () use ($by, $plan, $approve, $reason) {
            $locked = VisitPlan::whereKey($plan->id)->lockForUpdate()->first();
            $problems = VisitPlanRules::decideProblems($locked->status, self::isApprover($by, $locked), $approve, $reason);
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }
            $locked->update([
                'status' => $approve ? VisitPlanRules::APPROVED : VisitPlanRules::RETURNED,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'return_reason' => $approve ? null : trim((string) $reason),
            ]);
        });

        $plan->refresh();
        $plan->owner->notify(new VisitPlanUpdate($plan->id,
            'Week plan '.($approve ? 'approved' : 'returned'),
            'Week of '.$plan->week_start->format('j M').' · by '.$by->name.($approve ? '' : ' · “'.trim((string) $reason).'”')));
    }

    /**
     * Check in to a visit on the spot.
     *
     * @param  array{method: string|null, lat?: mixed, lng?: mixed, accuracy?: mixed, note?: string|null}  $fix
     */
    public function checkIn(User $by, Activity $visit, array $fix, ?Carbon $at = null): void
    {
        $at ??= now();
        DB::transaction(function () use ($by, $visit, $fix, $at) {
            $a = Activity::whereKey($visit->id)->lockForUpdate()->first();
            abort_unless($a->owner_id === $by->id, 403);
            $problems = VisitRules::checkInProblems([
                ...$fix,
                'status' => $a->status,
                'checked_in' => $a->checked_in_at !== null,
                'date' => $a->starts_at->toDateString(),
                'today' => $at->toDateString(),
            ]);
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }
            $gps = $fix['method'] === VisitRules::GPS;
            $a->update([
                'checked_in_at' => $at,
                'check_in_method' => $fix['method'],
                'check_in_lat' => $gps ? round((float) $fix['lat'], 6) : null,
                'check_in_lng' => $gps ? round((float) $fix['lng'], 6) : null,
                'check_in_accuracy_m' => $gps ? (int) round((float) $fix['accuracy']) : null,
                'check_in_note' => trim((string) ($fix['note'] ?? '')) ?: null,
            ]);
        });
    }

    /**
     * A visit outside the approved plan: logged now (or when it was made on the phone), with its
     * reason, and checked in.
     *
     * @param  array{account_id: int, reason: string, purpose?: string|null, method: string|null, lat?: mixed, lng?: mixed, accuracy?: mixed, note?: string|null}  $data
     */
    public function unplanned(User $by, array $data, ?Carbon $at = null): Activity
    {
        $at ??= now();

        return DB::transaction(function () use ($by, $data, $at) {
            $visit = $this->activities->plan($by, [
                'type' => self::VISIT_TYPE,
                'subject' => trim((string) ($data['purpose'] ?? '')) ?: 'Unplanned visit',
                'starts_at' => $at->format('Y-m-d H:i:s'),
                'account_id' => $data['account_id'],
            ]);
            $visit->update(['unplanned_reason' => $data['reason']]);
            $this->checkIn($by, $visit, $data, $at);

            return $visit->refresh();
        });
    }

    /**
     * The week's days for display: date, label, and the visits of the plan on that day.
     *
     * @return list<array{date: string, label: string, today: bool}>
     */
    public static function days(string $weekStart): array
    {
        $out = [];
        for ($i = 0; $i < VisitPlanRules::DAYS; $i++) {
            $d = Carbon::parse($weekStart)->addDays($i);
            $out[] = ['date' => $d->toDateString(), 'label' => $d->format('D j M'), 'today' => $d->isToday()];
        }

        return $out;
    }
}
