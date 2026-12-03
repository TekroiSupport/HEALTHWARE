<?php

namespace App\Models;

use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Records a dealer sends from the portal: the dealer sees its own; Healthware sees those of
 * the dealer users in its scope (the RM over the dealer, national roles everything).
 */
trait DealerScoped
{
    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $table = $this->getTable();
        $query->where("{$table}.company", $user->company);
        if ($user->role === Role::Dealer) {
            $query->where("{$table}.dealer_card_code", $user->dealer_card_code ?? '');

            return;
        }
        $scope = $user->dataScope();
        if (! $scope->isEverything()) {
            $query->whereIn("{$table}.owner_id", $scope->ownerIds);
        }
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
