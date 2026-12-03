<?php

namespace App\Models;

use App\Domain\Orders\OrderRules;
use App\Domain\Posting\QueueStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer PO on an opportunity, on its way to a SAP sales order (docs/SPEC.md section 13).
 * Statuses: App\Domain\Orders\OrderRules.
 */
class OrderRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'po_date' => 'date',
            'deliver_by' => 'date',
            'po_value' => 'decimal:2',
            'overdue' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Opportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /**
     * @return BelongsTo<QuoteVersion, $this>
     */
    public function proforma(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class, 'quote_version_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return BelongsTo<QueueItem, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(QueueItem::class, 'queue_item_id');
    }

    /**
     * Queued and posted: SAP returned the sales order number.
     */
    public function orderNumber(): ?int
    {
        return $this->status === OrderRules::QUEUED && $this->job?->status === QueueStatus::Posted ? $this->job->sap_docnum : null;
    }

    /**
     * Where it stands, as screens say it.
     */
    public function statusLabel(): string
    {
        return $this->orderNumber() !== null ? OrderRules::label(OrderRules::ORDERED) : OrderRules::label($this->status);
    }

    /**
     * Order requests of opportunities the user may see (section 3.2).
     *
     * @param  Builder<OrderRequest>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('opportunity_id', Opportunity::query()->visibleTo($user)->select('opportunities.id'));
    }
}
