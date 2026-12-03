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

    public const KINDS = [self::CHECK_IN, self::UNPLANNED, self::COMPLETE];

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

    private static function closedAs(string $status): string
    {
        return match ($status) {
            'COMPLETED' => 'marked done by someone else',
            'RESCHEDULED' => 'rescheduled',
            'CANCELLED' => 'cancelled',
            default => strtolower($status),
        };
    }
}
