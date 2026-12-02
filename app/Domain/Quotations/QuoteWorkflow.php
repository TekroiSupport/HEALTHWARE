<?php

namespace App\Domain\Quotations;

use App\Domain\Identity\Role;

/**
 * Life of a quotation version (docs/SPEC.md sections 9.1, 9.3):
 * Draft → Pending RM → Pending Sales Support → Pending NSM → Approved → Issued → Superseded | Expired | Accepted.
 * Sent back returns it to the Sales Exec to revise; Rejected ends it.
 *
 * Pure: the caller passes the version's status, its route steps and the current step.
 */
final class QuoteWorkflow
{
    public const DRAFT = 'DRAFT';

    public const PENDING = 'PENDING';

    public const SENT_BACK = 'SENT_BACK';

    public const REJECTED = 'REJECTED';

    public const APPROVED = 'APPROVED';

    public const ISSUED = 'ISSUED';

    public const SUPERSEDED = 'SUPERSEDED';

    public const EXPIRED = 'EXPIRED';

    public const ACCEPTED = 'ACCEPTED';

    public static function editable(string $status): bool
    {
        return in_array($status, [self::DRAFT, self::SENT_BACK], true);
    }

    /**
     * What stops the version going for approval, as plain sentences.
     *
     * @return list<string>
     */
    public static function submitProblems(string $status, int $lines, ?string $blocked, int $missingMspReasons): array
    {
        $out = [];
        if (! self::editable($status)) {
            $out[] = 'Only a draft or a sent-back version can be submitted.';
        }
        if ($lines === 0) {
            $out[] = 'Add at least one line.';
        }
        if ($blocked !== null) {
            $out[] = $blocked;
        }
        if ($missingMspReasons > 0) {
            $out[] = "Give a reason for every line below MSP ({$missingMspReasons} missing).";
        }

        return $out;
    }

    /**
     * Where a submitted version goes: the first step of its route, or straight to Approved.
     *
     * @param  list<Role>  $steps
     * @return array{status: string, step: Role|null}
     */
    public static function afterSubmit(array $steps): array
    {
        return $steps === [] ? ['status' => self::APPROVED, 'step' => null] : ['status' => self::PENDING, 'step' => $steps[0]];
    }

    /**
     * An approver acts on the current step.
     *
     * @param  list<Role>  $steps  the route, possibly with NSM added by a forward
     * @param  'approve'|'reject'|'send_back'|'forward'  $action
     * @return array{status: string, step: Role|null, steps: list<Role>}
     */
    public static function decide(array $steps, Role $current, string $action): array
    {
        return match ($action) {
            'reject' => ['status' => self::REJECTED, 'step' => null, 'steps' => $steps],
            'send_back' => ['status' => self::SENT_BACK, 'step' => null, 'steps' => $steps],
            // the RM wants more discount than they may give: the NSM decides too
            'forward' => (function () use ($steps, $current) {
                if ($current !== Role::Rm) {
                    throw new \InvalidArgumentException('Only the RM forwards to the NSM.');
                }
                if (! in_array(Role::Nsm, $steps, true)) {
                    $steps[] = Role::Nsm;
                }

                return ['status' => self::PENDING, 'step' => self::after($steps, $current), 'steps' => $steps];
            })(),
            'approve' => (function () use ($steps, $current) {
                $next = self::after($steps, $current);

                return $next === null
                    ? ['status' => self::APPROVED, 'step' => null, 'steps' => $steps]
                    : ['status' => self::PENDING, 'step' => $next, 'steps' => $steps];
            })(),
            default => throw new \InvalidArgumentException("Unknown action {$action}."),
        };
    }

    /**
     * Whether a remark is required for the action (everything but a plain approval).
     */
    public static function needsRemarks(string $action): bool
    {
        return in_array($action, ['reject', 'send_back', 'forward'], true);
    }

    /**
     * Whether an issued version has run out (valid until a date, inclusive).
     */
    public static function expired(string $status, ?string $validUntil, string $today): bool
    {
        return $status === self::ISSUED && $validUntil !== null && $validUntil < $today;
    }

    /**
     * @param  list<Role>  $steps
     */
    private static function after(array $steps, Role $current): ?Role
    {
        $i = array_search($current, $steps, true);

        return $i === false ? null : ($steps[$i + 1] ?? null);
    }

    public static function label(string $status, ?Role $step): string
    {
        return match ($status) {
            self::DRAFT => 'Draft',
            self::PENDING => 'Pending '.match ($step) {
                Role::Rm => 'RM', Role::Nsm => 'NSM', Role::Support => 'Sales Support', default => ''
            },
            self::SENT_BACK => 'Sent back',
            self::REJECTED => 'Rejected',
            self::APPROVED => 'Approved',
            self::ISSUED => 'Issued',
            self::SUPERSEDED => 'Superseded',
            self::EXPIRED => 'Expired',
            self::ACCEPTED => 'Accepted',
            default => $status,
        };
    }
}
