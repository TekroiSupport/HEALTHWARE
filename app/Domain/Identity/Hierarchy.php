<?php

namespace App\Domain\Identity;

/**
 * The reporting line Exec → RM → NSM (docs/SPEC.md section 3.2).
 *
 * Pure: built from a map of user id => [role, manager id] that the caller loads.
 */
final class Hierarchy
{
    /**
     * @param  array<int, array{role: Role, manager: int|null}>  $users
     */
    public function __construct(private readonly array $users) {}

    /**
     * Everyone who reports to the user, directly or through others. Excludes the user.
     *
     * @return list<int>
     */
    public function reportsOf(int $userId): array
    {
        $children = [];
        foreach ($this->users as $id => $user) {
            if ($user['manager'] !== null) {
                $children[$user['manager']][] = $id;
            }
        }

        $found = [];
        $queue = $children[$userId] ?? [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if ($id === $userId || isset($found[$id])) {
                continue; // a loop in bad data must not hang the request
            }
            $found[$id] = true;
            array_push($queue, ...($children[$id] ?? []));
        }

        $ids = array_keys($found);
        sort($ids);

        return $ids;
    }

    /**
     * Why the user cannot report to the proposed manager, or null when they can.
     *
     * Sales Execs, Clinical Apps and dealers report to an RM, RMs report to the NSM, the NSM
     * reports to nobody in the CRM. Other roles may have any manager or none.
     */
    public static function managerProblem(int $userId, Role $role, ?int $managerId, ?Role $managerRole, self $current): ?string
    {
        $required = match ($role) {
            // a dealer reports to the Healthware RM who looks after it, who approves its orders (section 12)
            Role::Exec, Role::ClinicalApps, Role::Dealer => Role::Rm,
            Role::Rm => Role::Nsm,
            default => null,
        };

        if ($role === Role::Nsm) {
            return $managerId === null ? null : 'The National Sales Manager does not report to anyone in the CRM.';
        }

        if ($required !== null && $managerId === null) {
            return $role->label().' must report to a '.$required->label().'.';
        }

        if ($managerId === null) {
            return null;
        }

        if ($managerId === $userId) {
            return 'A user cannot report to themselves.';
        }

        if ($required !== null && $managerRole !== $required) {
            return $role->label().' must report to a '.$required->label().'.';
        }

        if (in_array($managerId, $current->reportsOf($userId), true)) {
            return 'That manager already reports to this user.';
        }

        return null;
    }
}
