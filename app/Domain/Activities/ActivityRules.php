<?php

namespace App\Domain\Activities;

/**
 * Rules for activities (docs/SPEC.md section 14).
 *
 * Statuses: Planned → Completed | Rescheduled | Cancelled. A planned activity past
 * its time is shown as Overdue. Rescheduling closes the old activity as Rescheduled
 * and plans a new one, so plan vs actual stays countable.
 *
 * Pure.
 */
final class ActivityRules
{
    public const PLANNED = 'PLANNED';

    public const COMPLETED = 'COMPLETED';

    public const RESCHEDULED = 'RESCHEDULED';

    public const CANCELLED = 'CANCELLED';

    /** Next action meaning "nothing to do". */
    public const NO_NEXT_ACTION = 'NONE';

    /** Minutes before an activity that its reminder pops up. */
    public const REMIND_BEFORE_MINUTES = 30;

    /** Days without any activity after which an open opportunity is flagged (prototype: "No activity 30 d"). */
    public const INACTIVE_DAYS = 30;

    /**
     * What a new or edited activity is missing.
     *
     * @param  array{type?: string|null, starts_at?: string|null, links?: int}  $a  starts_at as Y-m-d H:i
     * @return array<string, string>
     */
    public static function planProblems(array $a): array
    {
        $out = [];
        if (trim((string) ($a['type'] ?? '')) === '') {
            $out['type'] = 'Choose the type of activity.';
        }
        if (trim((string) ($a['starts_at'] ?? '')) === '') {
            $out['starts_at'] = 'Choose the date and time.';
        }
        if (($a['links'] ?? 0) < 1) {
            $out['links'] = 'Link the activity to a lead, opportunity, account or doctor.';
        }

        return $out;
    }

    /**
     * What completing an activity needs (section 14): an outcome, and a follow-up date
     * after today unless the next action is None. A demo also needs its feedback form,
     * which arrives with the Demos module.
     *
     * @param  array{outcome?: string|null, next_action?: string|null, follow_up_on?: string|null, remarks?: string|null, today: string}  $in
     * @return array<string, string>
     */
    public static function completeProblems(string $status, string $type, array $in): array
    {
        if ($status !== self::PLANNED) {
            return ['status' => 'Only a planned activity can be completed.'];
        }

        $out = [];
        if (trim((string) ($in['outcome'] ?? '')) === '') {
            $out['outcome'] = 'Choose the outcome.';
        } elseif ($in['outcome'] === 'OTHER' && trim((string) ($in['remarks'] ?? '')) === '') {
            $out['remarks'] = 'Say what the outcome was.';
        }

        $next = trim((string) ($in['next_action'] ?? ''));
        if ($next === '') {
            $out['next_action'] = 'Choose the next action, or None.';
        } elseif ($next !== self::NO_NEXT_ACTION) {
            $date = trim((string) ($in['follow_up_on'] ?? ''));
            if ($date === '') {
                $out['follow_up_on'] = 'Set the follow-up date.';
            } elseif ($date <= $in['today']) {
                $out['follow_up_on'] = 'The follow-up date must be after today.';
            }
        }

        return $out;
    }

    public static function isOverdue(string $status, string $startsAt, string $now): bool
    {
        return $status === self::PLANNED && $startsAt < $now;
    }

    /**
     * Whether a reminder is due now: planned, starting within the reminder window, not yet reminded.
     */
    public static function reminderDue(string $status, string $startsAt, ?string $remindedAt, string $now, string $windowEnd): bool
    {
        return $status === self::PLANNED && $remindedAt === null && $startsAt >= $now && $startsAt <= $windowEnd;
    }

    /**
     * The activity type a lead's "how you contacted them" maps to (section 7.1, step 2).
     */
    public static function typeForCommunication(string $communication): string
    {
        return match ($communication) {
            'CALL', 'VIDEO' => 'CALL',
            'VISIT' => 'SITE_VISIT',
            default => 'FOLLOW_UP', // WhatsApp, email, other
        };
    }

    /**
     * Escalation (section 9.4, decision D8): something waiting longer than the limit,
     * not escalated before.
     */
    public static function escalationDue(string $since, ?string $escalatedAt, string $now, int $hours): bool
    {
        return $escalatedAt === null && strtotime($since) <= strtotime($now) - $hours * 3600;
    }

    public static function label(string $status, bool $overdue): string
    {
        return $overdue ? 'Overdue' : match ($status) {
            self::PLANNED => 'Planned',
            self::COMPLETED => 'Completed',
            self::RESCHEDULED => 'Rescheduled',
            self::CANCELLED => 'Cancelled',
            default => $status,
        };
    }
}
