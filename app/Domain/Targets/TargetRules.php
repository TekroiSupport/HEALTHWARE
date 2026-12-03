<?php

namespace App\Domain\Targets;

use App\Domain\Identity\Role;

/**
 * Who sets targets, when they are locked, and achievement (docs/SPEC.md section 15). Pure.
 */
final class TargetRules
{
    /**
     * The RM sets targets for their team's Sales Execs and the NSM for everyone. The Sales Exec
     * only reads them. A month Finance has locked cannot change.
     */
    public static function maySet(Role $role, bool $execInScope, bool $monthLocked): ?string
    {
        return match (true) {
            ! in_array($role, [Role::Rm, Role::Nsm], true) => 'Only the Regional Manager or the NSM sets targets.',
            ! $execInScope => 'This Sales Exec is not in your team.',
            $monthLocked => 'Finance has locked this month: its targets cannot change.',
            default => null,
        };
    }

    public static function mayLock(Role $role): bool
    {
        return $role === Role::Finance;
    }

    /**
     * Achievement as a percentage of target, one decimal; null without a target.
     */
    public static function percent(float $actual, float $target): ?float
    {
        return $target > 0 ? round($actual / $target * 100, 1) : null;
    }
}
