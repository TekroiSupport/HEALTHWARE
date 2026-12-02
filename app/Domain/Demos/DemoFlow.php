<?php

namespace App\Domain\Demos;

use App\Domain\Identity\Role;

/**
 * Life of a demo booking (docs/SPEC.md section 11.2):
 * Requested → Approved → PCPNDT pending (ultrasound) → Dispatched → At site → Returned
 * → Feedback done → Closed; Requested or Approved → Cancelled; Requested → Rejected.
 *
 * An ultrasound demo goes from Requested to PCPNDT pending on approval, and to Approved
 * when Regulatory clears the documents: Approved always means "may be dispatched". A
 * site whose PCPNDT clearance on file covers the demo goes straight to Approved.
 *
 * Pure.
 */
final class DemoFlow
{
    public const REQUESTED = 'REQUESTED';

    public const PCPNDT_PENDING = 'PCPNDT_PENDING';

    public const APPROVED = 'APPROVED';

    public const DISPATCHED = 'DISPATCHED';

    public const AT_SITE = 'AT_SITE';

    public const RETURNED = 'RETURNED';

    public const FEEDBACK_DONE = 'FEEDBACK_DONE';

    public const CLOSED = 'CLOSED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    /** Statuses that hold the unit (all but the two dead ends). */
    public const HOLDING = [self::REQUESTED, self::PCPNDT_PENDING, self::APPROVED, self::DISPATCHED, self::AT_SITE, self::RETURNED, self::FEEDBACK_DONE, self::CLOSED];

    /** An approved booking, whatever happened since: what opportunity stage B needs. */
    public const APPROVED_OR_LATER = [self::PCPNDT_PENDING, self::APPROVED, self::DISPATCHED, self::AT_SITE, self::RETURNED, self::FEEDBACK_DONE, self::CLOSED];

    /** While the unit is booked or out, the end date can be extended. */
    public const EXTENDABLE = [self::PCPNDT_PENDING, self::APPROVED, self::DISPATCHED, self::AT_SITE];

    /**
     * action => [from statuses, who: approver | requester | regulatory | warehouse | engineer]
     */
    private const MOVES = [
        'approve' => [[self::REQUESTED], 'approver'],
        'reject' => [[self::REQUESTED], 'approver'],
        'cancel' => [[self::REQUESTED, self::PCPNDT_PENDING, self::APPROVED], 'requester|approver'],
        'clear_pcpndt' => [[self::PCPNDT_PENDING], 'regulatory'],
        'dispatch' => [[self::APPROVED], 'warehouse'],
        'arrive' => [[self::DISPATCHED], 'warehouse|engineer'],
        'return' => [[self::DISPATCHED, self::AT_SITE], 'warehouse'],
        'feedback' => [[self::RETURNED], 'engineer'],
        'close' => [[self::FEEDBACK_DONE], 'requester|approver'],
        'extend' => [self::EXTENDABLE, 'requester'],
        'decide_extension' => [self::EXTENDABLE, 'approver'],
    ];

    public static function label(string $status): string
    {
        return match ($status) {
            self::REQUESTED => 'Requested',
            self::PCPNDT_PENDING => 'PCPNDT pending',
            self::APPROVED => 'Approved',
            self::DISPATCHED => 'Dispatched',
            self::AT_SITE => 'At site',
            self::RETURNED => 'Returned',
            self::FEEDBACK_DONE => 'Feedback done',
            self::CLOSED => 'Closed',
            self::REJECTED => 'Rejected',
            self::CANCELLED => 'Cancelled',
            default => $status,
        };
    }

    /**
     * Where an action leads from a status, or null when it is not allowed from there.
     *
     * @param  bool  $needsPcpndt  an ultrasound demo at a site without a clearance that covers it
     */
    public static function next(string $status, string $action, bool $needsPcpndt): ?string
    {
        $move = self::MOVES[$action] ?? null;
        if ($move === null || ! in_array($status, $move[0], true)) {
            return null;
        }

        return match ($action) {
            'approve' => $needsPcpndt ? self::PCPNDT_PENDING : self::APPROVED,
            'reject' => self::REJECTED,
            'cancel' => self::CANCELLED,
            'clear_pcpndt' => self::APPROVED,
            'dispatch' => self::DISPATCHED,
            'arrive' => self::AT_SITE,
            'return' => self::RETURNED,
            'feedback' => self::FEEDBACK_DONE,
            'close' => self::CLOSED,
            'extend', 'decide_extension' => $status, // the dates change, not the status
        };
    }

    /**
     * Whether someone may take an action.
     *
     * @param  list<Role>  $roles  primary role and extra approver roles
     * @param  bool  $requesterSide  the requester, or their RM / the NSM
     */
    public static function mayAct(string $action, array $roles, bool $requesterSide): bool
    {
        $move = self::MOVES[$action] ?? null;
        if ($move === null || (in_array(Role::Admin, $roles, true) && count($roles) === 1)) {
            return false;
        }

        foreach (explode('|', $move[1]) as $who) {
            $ok = match ($who) {
                'approver' => in_array(Role::DemoApprover, $roles, true),
                'requester' => $requesterSide,
                'regulatory' => in_array(Role::Regulatory, $roles, true),
                'warehouse' => in_array(Role::Warehouse, $roles, true),
                'engineer' => in_array(Role::ClinicalApps, $roles, true),
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * What stops an extension request, as plain sentences.
     *
     * @return list<string>
     */
    public static function extensionProblems(string $status, string $currentEnd, string $newEnd, bool $alreadyPending): array
    {
        $out = [];
        if (! in_array($status, self::EXTENDABLE, true)) {
            $out[] = 'Only a booked demo that has not come back can be extended.';
        }
        if ($alreadyPending) {
            $out[] = 'An extension is already waiting for approval.';
        }
        if ($newEnd <= $currentEnd) {
            $out[] = 'The new end date must be after the current end date.';
        }

        return $out;
    }
}
