<?php

namespace App\Domain\Identity;

/**
 * What Admin may change about a user (docs/SPEC.md sections 3.3 and 23.8). Manager rules are
 * Hierarchy's.
 *
 * Pure.
 */
final class UserRules
{
    /**
     * The territory a role covers: regions for an RM, clusters for a Sales Exec or Clinical Apps;
     * national roles and dealers cover none.
     *
     * @return array<string, string>
     */
    public static function territoryProblems(Role $role, int $regions, int $clusters): array
    {
        return match ($role) {
            Role::Rm => match (true) {
                $clusters > 0 => ['clusters' => 'A Regional Manager covers regions, not clusters.'],
                $regions === 0 => ['regions' => 'Choose the regions the RM covers.'],
                default => [],
            },
            Role::Exec, Role::ClinicalApps => match (true) {
                $regions > 0 => ['regions' => $role->label().' covers clusters, not regions.'],
                $clusters === 0 => ['clusters' => 'Choose the clusters they cover.'],
                default => [],
            },
            default => $regions + $clusters > 0 ? ['regions' => $role->label().' sees every region; no territory to set.'] : [],
        };
    }

    /**
     * Admin cannot lock themselves out; a manager with active people under them is not switched
     * off until they are moved.
     *
     * @return array<string, string>
     */
    public static function changeProblems(bool $self, bool $wasActive, bool $active, ?Role $oldRole, Role $newRole, int $activeReports): array
    {
        $out = [];
        if ($self && ! $active) {
            $out['active'] = 'You cannot switch yourself off.';
        }
        if ($self && $oldRole !== null && $oldRole !== $newRole) {
            $out['role'] = 'You cannot change your own role.';
        }
        if ($wasActive && ! $active && $activeReports > 0) {
            $out['active'] = "{$activeReports} active ".($activeReports === 1 ? 'person reports' : 'people report').' to this user. Give them another manager first.';
        }
        if ($oldRole !== null && $oldRole !== $newRole && $activeReports > 0 && ! in_array($newRole, [Role::Rm, Role::Nsm], true)) {
            $out['role'] = "People report to this user; a {$newRole->label()} cannot be their manager.";
        }

        return $out;
    }
}
