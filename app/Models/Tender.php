<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A public tender (docs/SPEC.md section 23.4). Changed only through App\Services\Tenders.
 */
class Tender extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'estimated_value' => 'float', 'emd_amount' => 'float', 'our_price' => 'float', 'our_rank' => 'integer', 'quantity' => 'integer',
            'published_on' => 'date', 'pre_bid_on' => 'date', 'query_close_on' => 'date', 'bid_due_on' => 'date',
            'technical_opening_on' => 'date', 'financial_opening_on' => 'date', 'emd_valid_until' => 'date', 'emd_status_on' => 'date', 'closed_on' => 'date',
            'recommended_at' => 'datetime', 'decided_at' => 'datetime', 'checklist' => 'array', 'reminders_sent' => 'array',
        ];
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
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }

    /**
     * @return HasMany<TenderClause, $this>
     */
    public function clauses(): HasMany
    {
        return $this->hasMany(TenderClause::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<TenderLogEntry, $this>
     */
    public function log(): HasMany
    {
        return $this->hasMany(TenderLogEntry::class)->orderByDesc('logged_on')->orderByDesc('id');
    }

    /**
     * @return HasMany<TenderBid, $this>
     */
    public function bids(): HasMany
    {
        return $this->hasMany(TenderBid::class)->orderBy('rank');
    }

    /**
     * Tenders the user may see (section 3.2): owned within their scope, or for a buyer in their territory.
     *
     * @param  Builder<Tender>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('tenders.company', $user->company);
        $owners = $user->dataScope();
        $clusters = $user->territoryClusterIds();
        if ($owners->isEverything() || $clusters === null) {
            return;
        }
        $query->where(fn (Builder $q) => $q->whereIn('tenders.owner_id', $owners->ownerIds)
            ->orWhereIn('tenders.account_id', Account::query()->whereIn('cluster_id', $clusters)->select('id')));
    }
}
