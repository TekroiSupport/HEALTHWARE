<?php

namespace App\Domain\Leads;

use App\Domain\Identity\Role;

/**
 * Moving a lead to another region needs both Regional Managers (docs/SPEC.md section 7.2):
 * the RM whose region has the lead asks, the RM of the other region approves and assigns it
 * to one of their Sales Execs. The NSM assigns anywhere directly and needs neither.
 *
 * Pure.
 */
final class LeadTransfer
{
    public const PENDING = 'PENDING';

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    /**
     * @param  bool  $leadInMyRegion  the lead's cluster, or its owner, is in the RM's team
     */
    public static function mayRequest(Role $role, bool $leadInMyRegion, bool $toMyOwnRegion, bool $open, bool $pending): ?string
    {
        return match (true) {
            $role !== Role::Rm => 'Only the Regional Manager sends a lead to another region.',
            ! $leadInMyRegion => 'This lead is not in your region.',
            $toMyOwnRegion => 'That is your own region: assign the lead instead.',
            ! $open => 'Reopen the lead first.',
            $pending => 'A transfer of this lead is already waiting.',
            default => null,
        };
    }

    public static function mayDecide(Role $role, bool $toMyRegion, string $status): ?string
    {
        return match (true) {
            $status !== self::PENDING => 'This transfer has been decided already.',
            $role !== Role::Rm || ! $toMyRegion => 'Only the Regional Manager of the receiving region decides.',
            default => null,
        };
    }
}
