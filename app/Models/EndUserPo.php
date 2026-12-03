<?php

namespace App\Models;

use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An end user's PO to a dealer, served by one or more dealer orders (docs/SPEC.md section 12).
 */
class EndUserPo extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['po_date' => 'date', 'total' => 'decimal:2'];
    }

    public function reference(): string
    {
        return 'EUPO-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @return HasMany<EndUserPoLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(EndUserPoLine::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Opportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Same scope as dealer orders.
     *
     * @param  Builder<EndUserPo>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('end_user_pos.company', $user->company);
        if ($user->role === Role::Dealer) {
            // a dealer sees its own, whoever raised them (section 12)
            $query->where('end_user_pos.dealer_card_code', $user->dealer_card_code ?? '');

            return;
        }
        $scope = $user->dataScope();
        if (! $scope->isEverything()) {
            $query->whereIn('end_user_pos.owner_id', $scope->ownerIds);
        }
    }
}
