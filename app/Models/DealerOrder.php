<?php

namespace App\Models;

use App\Domain\Dealers\DealerOrderRules;
use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dealer's order to Healthware (docs/SPEC.md section 12). Statuses: App\Domain\Dealers\DealerOrderRules.
 */
class DealerOrder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['po_date' => 'date', 'deliver_by' => 'date', 'total' => 'decimal:2', 'overdue' => 'array', 'approver_role' => Role::class];
    }

    public function reference(): string
    {
        return 'DO-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @return HasMany<DealerOrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(DealerOrderLine::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<DealerOrderEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(DealerOrderEvent::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Opportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /**
     * @return BelongsTo<QueueItem, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(QueueItem::class, 'queue_item_id');
    }

    public function orderNumber(): ?int
    {
        return $this->status === DealerOrderRules::QUEUED && $this->job?->status === QueueStatus::Posted ? $this->job->sap_docnum : null;
    }

    public function shownStatus(): string
    {
        return $this->orderNumber() !== null ? DealerOrderRules::ORDERED : $this->status;
    }

    /**
     * Dealer orders the user may see: raised within their scope; national roles see all
     * of their company's (section 3.2). A dealer sees its own in the portal (section 12).
     *
     * @param  Builder<DealerOrder>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('dealer_orders.company', $user->company);
        if ($user->role === Role::Dealer) {
            // a dealer sees its own, whoever raised them (section 12)
            $query->where('dealer_orders.dealer_card_code', $user->dealer_card_code ?? '');

            return;
        }
        $scope = $user->dataScope();
        if (! $scope->isEverything()) {
            $query->whereIn('dealer_orders.owner_id', $scope->ownerIds);
        }
    }
}
