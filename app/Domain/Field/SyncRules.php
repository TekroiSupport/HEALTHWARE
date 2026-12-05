<?php

namespace App\Domain\Field;

/**
 * Changes made on the field app without signal, applied when the phone is back online
 * (docs/SPEC.md section 14, "Offline"). A change keeps the time it was made on the phone.
 * When the record changed on the server meanwhile, the change is not applied: the user is
 * shown both sides and chooses. Nothing is silently overwritten.
 *
 * Pure.
 */
final class SyncRules
{
    public const CHECK_IN = 'check_in';

    public const UNPLANNED = 'unplanned';

    public const COMPLETE = 'complete';

    /** An approver's decision on a quotation, made on the phone (prototype "Approval"). */
    public const QUOTE_DECISION = 'quote_decision';

    /** An RM's decision on a week plan, made on the phone (prototype "Plan review"). */
    public const PLAN_DECISION = 'plan_decision';

    /** A new lead entered without signal (section 7.1): the duplicate check runs when it arrives. */
    public const NEW_LEAD = 'new_lead';

    public const KINDS = [self::CHECK_IN, self::UNPLANNED, self::COMPLETE, self::QUOTE_DECISION, self::PLAN_DECISION, self::NEW_LEAD];

    public const APPLIED = 'applied';

    public const CONFLICT = 'conflict';

    public const FAILED = 'failed';

    /** A change older than this is not applied: it is done on the activity instead. */
    public const MAX_AGE_DAYS = 7;

    /** How far ahead of the server the phone's clock may be. */
    public const CLOCK_AHEAD_MINUTES = 10;

    /**
     * What is wrong with the time a change was made on the phone. Both Y-m-d H:i:s, server time zone.
     */
    public static function recordedAtProblem(?string $at, string $now): ?string
    {
        if ($at === null || strtotime($at) === false) {
            return 'The time it was saved on the phone is missing.';
        }
        if (strtotime($at) > strtotime($now) + self::CLOCK_AHEAD_MINUTES * 60) {
            return 'The phone\'s clock is ahead of the real time. Correct the phone\'s date and time, then sync again.';
        }
        if (strtotime($at) < strtotime($now) - self::MAX_AGE_DAYS * 86400) {
            return 'It was saved on the phone more than '.self::MAX_AGE_DAYS.' days ago and can no longer be synced. Enter it on the activity.';
        }

        return null;
    }

    /**
     * A check-in made offline against the visit as it is now on the server. The first check-in is kept.
     *
     * @return array{message: string, canKeepMine: bool}|null
     */
    public static function checkInConflict(string $status, ?string $checkedInAt): ?array
    {
        if ($checkedInAt !== null) {
            return ['message' => 'This visit was already checked in at '.date('H:i', strtotime($checkedInAt)).'. The first check-in is kept.', 'canKeepMine' => false];
        }
        if ($status !== 'PLANNED') {
            return ['message' => 'This visit was '.self::closedAs($status).' while you were offline, so it was not checked in.', 'canKeepMine' => false];
        }

        return null;
    }

    /**
     * An outcome logged offline against the visit as it is now. If it was closed elsewhere (done,
     * rescheduled or cancelled) the user may keep theirs as a new visit of its own.
     *
     * @return array{message: string, canKeepMine: bool}|null
     */
    public static function completeConflict(string $status): ?array
    {
        if ($status === 'PLANNED') {
            return null;
        }

        return ['message' => 'This activity was '.self::closedAs($status).' while you were offline. Keep yours as a separate activity, or discard it.', 'canKeepMine' => true];
    }

    /**
     * A decision made on the phone applies only if the quotation version is still at the step
     * the approver saw (prototype: "applies only if the version is unchanged at sync").
     *
     * @param  string  $statusNow  the version's status now
     * @param  string|null  $stepNow  the role it waits for now
     * @param  string|null  $stepSeen  the role it waited for when the approver decided
     * @param  string  $statusLabelNow  how the status reads now, e.g. "Approved", "Pending NSM"
     * @return array{message: string, canKeepMine: bool}|null
     */
    public static function quoteDecisionConflict(string $statusNow, ?string $stepNow, ?string $stepSeen, string $statusLabelNow): ?array
    {
        if ($statusNow === 'PENDING' && $stepNow !== null && $stepNow === $stepSeen) {
            return null;
        }

        return ['message' => "This quotation changed while you were offline: it is now {$statusLabelNow}. Your decision was not applied.", 'canKeepMine' => false];
    }

    /**
     * A plan decision applies only if the plan is still waiting for approval.
     *
     * @return array{message: string, canKeepMine: bool}|null
     */
    public static function planDecisionConflict(string $statusNow, string $statusLabelNow): ?array
    {
        return $statusNow === 'SUBMITTED' ? null
            : ['message' => 'This week plan changed while you were offline: it is now '.strtolower($statusLabelNow).'. Your decision was not applied.', 'canKeepMine' => false];
    }

    private static function closedAs(string $status): string
    {
        return match ($status) {
            'COMPLETED' => 'marked done by someone else',
            'RESCHEDULED' => 'rescheduled',
            'CANCELLED' => 'cancelled',
            default => strtolower($status),
        };
    }

    /**
     * A lead entered offline that looks like a record already there: held until the person saves
     * it anyway with a reason (as on the Leads page), or discards it.
     *
     * @param  list<array{kind: string, name: string, detail: string}>  $matches
     * @return array{message: string, canKeepMine: bool, needsReason: bool, matches: list<array{kind: string, name: string, detail: string}>}|null
     */
    public static function newLeadConflict(array $matches, ?string $reason): ?array
    {
        if ($matches === [] || trim((string) $reason) !== '') {
            return null;
        }

        return [
            'message' => count($matches) === 1 ? 'This looks like a record already in the CRM.' : 'This looks like '.count($matches).' records already in the CRM.',
            'canKeepMine' => true, 'needsReason' => true,
            'matches' => array_map(fn ($m) => ['kind' => $m['kind'], 'name' => $m['name'], 'detail' => $m['detail']], array_slice($matches, 0, 5)),
        ];
    }
}
