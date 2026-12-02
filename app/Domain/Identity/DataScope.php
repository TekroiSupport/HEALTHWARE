<?php

namespace App\Domain\Identity;

/**
 * Which record owners a user may see (docs/SPEC.md section 3.2).
 *
 * Pure. Region, Cluster and dealer filters are applied on top of this by each
 * module's query; this decides the owner part only.
 */
final class DataScope
{
    /**
     * @param  list<int>|null  $ownerIds  null means every owner (national scope)
     */
    private function __construct(
        public readonly Scope $level,
        public readonly ?array $ownerIds,
    ) {}

    public static function for(int $userId, Role $role, Hierarchy $hierarchy): self
    {
        return match ($role->scope()) {
            Scope::Own => new self(Scope::Own, [$userId]),
            Scope::Team => new self(Scope::Team, [$userId, ...$hierarchy->reportsOf($userId)]),
            Scope::National => new self(Scope::National, null),
            // A dealer owns no CRM records; modules filter by the dealer's business partner.
            Scope::Dealer => new self(Scope::Dealer, []),
        };
    }

    public function isEverything(): bool
    {
        return $this->ownerIds === null;
    }

    public function allowsOwner(?int $ownerId): bool
    {
        if ($this->ownerIds === null) {
            return true;
        }

        return $ownerId !== null && in_array($ownerId, $this->ownerIds, true);
    }

    /**
     * Narrow to the owners a filter asks for. A filter can never widen the scope:
     * owners outside it are dropped (section 3.2).
     *
     * @param  list<int>  $requested
     */
    public function narrowTo(array $requested): self
    {
        $ids = $this->ownerIds === null
            ? array_values(array_unique($requested))
            : array_values(array_intersect($this->ownerIds, $requested));

        return new self($this->level, $ids);
    }
}
