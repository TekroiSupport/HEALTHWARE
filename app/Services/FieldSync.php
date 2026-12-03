<?php

namespace App\Services;

use App\Domain\Field\SyncRules;
use App\Domain\Lookups\LookupList;
use App\Domain\Visits\VisitPlanRules;
use App\Domain\Visits\VisitRules;
use App\Models\Account;
use App\Models\Activity;
use App\Models\FieldChange;
use App\Models\Lookup;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Models\VisitPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Applies the changes the field app made offline, one at a time, in the order they were made
 * (docs/SPEC.md section 14). The phone's id for a change makes sending it twice harmless; a change
 * that meets a record changed meanwhile comes back as a conflict for the user to decide.
 */
final class FieldSync
{
    public function __construct(private readonly Visits $visits, private readonly Activities $activities, private readonly QuoteApprovals $approvals) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, message: string, activityId?: int, canKeepMine?: bool, errors?: array<string, string>}
     */
    public function apply(User $user, string $clientId, string $kind, array $payload, bool $keepMine): array
    {
        $done = FieldChange::where('user_id', $user->id)->where('client_id', $clientId)->first();
        // applied once is applied; a conflict stays one until the user decides; a failed change is tried again
        if ($done !== null && ($done->status === SyncRules::APPLIED || ($done->status === SyncRules::CONFLICT && ! $keepMine))) {
            return $done->result;
        }

        $at = $this->madeAt($payload['at'] ?? null);
        $result = $this->run($user, $kind, $payload, $at, $keepMine);

        try {
            FieldChange::updateOrCreate(['user_id' => $user->id, 'client_id' => $clientId],
                ['kind' => $kind, 'status' => $result['status'], 'made_at' => $at, 'payload' => $payload, 'result' => $result]);
        } catch (QueryException) {
            // the same change arrived twice at once: the first one's record stands
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function run(User $user, string $kind, array $payload, ?Carbon $at, bool $keepMine): array
    {
        if (! in_array($kind, SyncRules::KINDS, true)) {
            return $this->failed('This kind of change is not known.');
        }
        $problem = SyncRules::recordedAtProblem($at?->format('Y-m-d H:i:s'), now()->format('Y-m-d H:i:s'));
        if ($problem !== null) {
            return $this->failed($problem);
        }
        $v = Validator::make($payload, $this->rules($kind));
        if ($v->fails()) {
            return $this->failed('Some of it is not valid.', array_map(fn ($m) => $m[0], $v->errors()->toArray()));
        }
        $data = $v->validated();

        try {
            return DB::transaction(fn () => match ($kind) {
                SyncRules::CHECK_IN => $this->checkIn($user, $data, $at),
                SyncRules::UNPLANNED => $this->unplanned($user, $data, $at),
                SyncRules::COMPLETE => $this->complete($user, $data, $at, $keepMine),
                SyncRules::QUOTE_DECISION => $this->quoteDecision($user, $data),
                SyncRules::PLAN_DECISION => $this->planDecision($user, $data),
            });
        } catch (ValidationException $e) {
            return $this->failed('It could not be saved.', array_map(fn ($m) => $m[0], $e->errors()));
        }
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function checkIn(User $user, array $d, Carbon $at): array
    {
        $a = Activity::where('owner_id', $user->id)->lockForUpdate()->find($d['activity_id']);
        if ($a === null) {
            return $this->failed('This visit is not yours, or no longer exists.');
        }
        $conflict = SyncRules::checkInConflict($a->status, $a->checked_in_at?->format('Y-m-d H:i:s'));
        if ($conflict !== null) {
            return ['status' => SyncRules::CONFLICT, ...$conflict, 'activityId' => $a->id];
        }
        $this->visits->checkIn($user, $a, $d, $at);

        return ['status' => SyncRules::APPLIED, 'message' => 'Checked in at '.$at->format('H:i').'.', 'activityId' => $a->id];
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function unplanned(User $user, array $d, Carbon $at): array
    {
        if (! Visits::mayPlan($user) || ! Account::query()->visibleTo($user)->whereKey($d['account_id'])->exists()) {
            return $this->failed('This account is not one of yours.');
        }
        $labels = array_column(Lookup::options(LookupList::UnplannedVisitReason), 'label', 'code');
        $visit = $this->visits->unplanned($user, [...$d, 'purpose' => 'Unplanned visit · '.($labels[$d['reason']] ?? $d['reason'])], $at);

        return ['status' => SyncRules::APPLIED, 'message' => 'Unplanned visit saved, checked in at '.$at->format('H:i').'.', 'activityId' => $visit->id];
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function complete(User $user, array $d, Carbon $at, bool $keepMine): array
    {
        $a = Activity::where('owner_id', $user->id)->lockForUpdate()->find($d['activity_id']);
        if ($a === null) {
            return $this->failed('This activity is not yours, or no longer exists.');
        }
        $in = ['outcome' => $d['outcome'], 'next_action' => $d['next_action'], 'follow_up_on' => $d['follow_up_on'] ?? null, 'remarks' => $d['remarks'] ?? null];

        $conflict = SyncRules::completeConflict($a->status);
        if ($conflict !== null && ! $keepMine) {
            return ['status' => SyncRules::CONFLICT, ...$conflict, 'activityId' => $a->id];
        }
        if ($conflict !== null) {
            // kept as an activity of its own, done when it was done on the phone
            $a = $this->activities->plan($user, [
                ...$a->only(['type', 'subject', 'lead_id', 'opportunity_id', 'account_id', 'doctor_id']),
                'starts_at' => $at->format('Y-m-d H:i:s'),
                'remarks' => 'Logged on the phone offline',
            ]);
        }
        $followUp = $this->activities->complete($user, $a, $in, $at->toDateString());

        return ['status' => SyncRules::APPLIED, 'message' => $followUp ? 'Done. Follow-up planned for '.$followUp->starts_at->format('D j M').'.' : 'Done.', 'activityId' => $a->id];
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function quoteDecision(User $user, array $d): array
    {
        $v = QuoteVersion::query()->visibleTo($user)->with('opportunity')->lockForUpdate()->find($d['version_id']);
        if ($v === null) {
            return $this->failed('This quotation is not one you can see.');
        }
        $conflict = SyncRules::quoteDecisionConflict($v->status, $v->pending_role?->value, $d['seen_step'], $v->statusLabel());
        if ($conflict !== null) {
            return ['status' => SyncRules::CONFLICT, ...$conflict];
        }
        if (! $this->approvals->mayDecide($user, $v)) {
            return $this->failed('This quotation is not waiting for you.');
        }
        $this->approvals->decide($user, $v, $d['action'], $d['remarks'] ?? null);
        $done = ['approve' => 'Approved', 'reject' => 'Rejected', 'send_back' => 'Sent back', 'forward' => 'Forwarded to the NSM'][$d['action']];

        return ['status' => SyncRules::APPLIED, 'message' => "{$done}: {$v->quote_no} v{$v->version}. The Sales Exec has been told."];
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function planDecision(User $user, array $d): array
    {
        $plan = VisitPlan::query()->visibleTo($user)->lockForUpdate()->find($d['plan_id']);
        if ($plan === null) {
            return $this->failed('This week plan is not one you can see.');
        }
        $conflict = SyncRules::planDecisionConflict($plan->status, VisitPlanRules::label($plan->status));
        if ($conflict !== null) {
            return ['status' => SyncRules::CONFLICT, ...$conflict];
        }
        $this->visits->decide($user, $plan, (bool) $d['approve'], $d['reason'] ?? null);

        return ['status' => SyncRules::APPLIED, 'message' => $d['approve'] ? 'Week plan approved.' : 'Week plan returned.'];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(string $kind): array
    {
        $fix = [
            'method' => ['required', 'in:'.VisitRules::GPS.','.VisitRules::NO_FIX],
            'lat' => ['nullable', 'numeric'], 'lng' => ['nullable', 'numeric'], 'accuracy' => ['nullable', 'numeric'],
            'note' => ['nullable', 'string', 'max:250'],
        ];

        return match ($kind) {
            SyncRules::CHECK_IN => ['activity_id' => ['required', 'integer'], ...$fix],
            SyncRules::UNPLANNED => ['account_id' => ['required', 'integer'], 'reason' => ['required', Lookup::rule(LookupList::UnplannedVisitReason)], ...$fix],
            SyncRules::COMPLETE => [
                'activity_id' => ['required', 'integer'],
                'outcome' => ['nullable', Lookup::rule(LookupList::CallOutcome)],
                'next_action' => ['nullable', Lookup::rule(LookupList::NextAction)],
                'follow_up_on' => ['nullable', 'date_format:Y-m-d'],
                'remarks' => ['nullable', 'string', 'max:2000'],
            ],
            SyncRules::QUOTE_DECISION => [
                'version_id' => ['required', 'integer'],
                'action' => ['required', 'in:approve,reject,send_back,forward'],
                'remarks' => ['nullable', 'string', 'max:1000'],
                'seen_step' => ['required', 'string', 'max:10'],
            ],
            SyncRules::PLAN_DECISION => [
                'plan_id' => ['required', 'integer'],
                'approve' => ['required', 'boolean'],
                'reason' => ['nullable', 'string', 'max:500'],
            ],
        };
    }

    private function madeAt(mixed $at): ?Carbon
    {
        if (! is_string($at) || $at === '') {
            return null;
        }
        try {
            return Carbon::parse($at)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function failed(string $message, array $errors = []): array
    {
        return ['status' => SyncRules::FAILED, 'message' => $message, 'errors' => $errors];
    }
}
