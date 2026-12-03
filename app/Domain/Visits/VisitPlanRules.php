<?php

namespace App\Domain\Visits;

/**
 * The week plan (docs/SPEC.md sections 14 and 23.7): the Exec plans the week's visits by
 * cluster and day, submits the plan, and their RM approves it before Monday.
 *
 * Statuses: Draft → Submitted → Approved, or Returned with a reason (then edited and
 * submitted again). An approved plan is fixed: a visit made outside it is logged as an
 * unplanned visit, so plan vs actual stays honest.
 *
 * Pure.
 */
final class VisitPlanRules
{
    public const DRAFT = 'DRAFT';

    public const SUBMITTED = 'SUBMITTED';

    public const APPROVED = 'APPROVED';

    public const RETURNED = 'RETURNED';

    /** Days of the plan, Monday to Saturday, as in the prototype. */
    public const DAYS = 6;

    /** The Monday of the week a date (Y-m-d) falls in. */
    public static function weekStart(string $date): string
    {
        $t = strtotime($date);

        return date('Y-m-d', strtotime('-'.((int) date('N', $t) - 1).' days', $t));
    }

    public static function editable(string $status): bool
    {
        return in_array($status, [self::DRAFT, self::RETURNED], true);
    }

    /**
     * What adding a visit to the plan is missing. Dates are Y-m-d.
     *
     * @return array<string, string>
     */
    public static function addProblems(string $status, string $weekStart, string $date, string $today, bool $hasAccount): array
    {
        if (! self::editable($status)) {
            return ['plan' => $status === self::SUBMITTED
                ? 'The plan is waiting for approval. Ask your manager to return it to change it.'
                : 'The plan is approved. Log a visit outside it as an unplanned visit.'];
        }

        $out = [];
        $last = date('Y-m-d', strtotime($weekStart.' +'.(self::DAYS - 1).' days'));
        if ($date < $weekStart || $date > $last) {
            $out['date'] = 'Choose a day from Monday to Saturday of this week.';
        } elseif ($date < $today) {
            $out['date'] = 'That day has passed.';
        }
        if (! $hasAccount) {
            $out['account_id'] = 'Choose the hospital or clinic.';
        }

        return $out;
    }

    /**
     * What submitting the plan needs: at least one visit, and the week not over.
     *
     * @return array<string, string>
     */
    public static function submitProblems(string $status, int $visits, string $weekStart, string $today): array
    {
        if (! self::editable($status)) {
            return ['plan' => 'The plan is already '.strtolower(self::label($status)).'.'];
        }
        if ($visits < 1) {
            return ['plan' => 'Add at least one visit before submitting.'];
        }
        if (date('Y-m-d', strtotime($weekStart.' +'.(self::DAYS - 1).' days')) < $today) {
            return ['plan' => 'This week is over.'];
        }

        return [];
    }

    /**
     * What approving or returning needs: a submitted plan, the right person, and a reason to return.
     *
     * @return array<string, string>
     */
    public static function decideProblems(string $status, bool $isApprover, bool $approve, ?string $reason): array
    {
        if (! $isApprover) {
            return ['plan' => 'Only the manager of the person who planned can decide.'];
        }
        if ($status !== self::SUBMITTED) {
            return ['plan' => 'Only a submitted plan can be approved or returned.'];
        }
        if (! $approve && trim((string) $reason) === '') {
            return ['reason' => 'Say what to change.'];
        }

        return [];
    }

    /**
     * Who decides a plan: the owner's manager; the NSM decides any plan. Never the owner.
     */
    public static function isApprover(int $userId, bool $userIsNsm, int $ownerId, ?int $ownerManagerId): bool
    {
        if ($userId === $ownerId) {
            return false;
        }

        return $userIsNsm || $userId === $ownerManagerId;
    }

    /**
     * Whether something happened before the week began (the spec's "before Monday").
     * $at is Y-m-d H:i:s.
     */
    public static function beforeWeek(?string $at, string $weekStart): bool
    {
        return $at !== null && $at < $weekStart.' 00:00:00';
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::DRAFT => 'Draft',
            self::SUBMITTED => 'Waiting for approval',
            self::APPROVED => 'Approved',
            self::RETURNED => 'Returned',
            default => $status,
        };
    }
}
