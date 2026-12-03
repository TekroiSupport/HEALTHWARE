<?php

namespace App\Models;

use App\Domain\Identity\Role;
use App\Domain\Opportunities\Stage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An opportunity (docs/SPEC.md section 7.3). Created and changed only through App\Services\Opportunities.
 *
 * @property Stage $stage
 */
class Opportunity extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'stage' => Stage::class,
            'stage_before_close' => Stage::class,
            'expected_value' => 'decimal:2',
            'expected_close_on' => 'date',
            'closed_at' => 'datetime',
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
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return HasMany<OpportunityLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(OpportunityLine::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return HasMany<OpportunityHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(OpportunityHistory::class);
    }

    public function contact(): ?string
    {
        return $this->doctor?->name ?? $this->contact_name;
    }

    public function weightedValue(): float
    {
        // robotic: the probability the Exec set, by default the stage's [D9]
        $probability = $this->pipeline === 'robotic' ? $this->robotic?->probability : null;

        return (float) $this->expected_value * ($probability !== null && $this->stage->isOpen() ? $probability / 100 : $this->stage->weight());
    }

    public function isRobotic(): bool
    {
        return $this->pipeline === 'robotic';
    }

    /**
     * @return HasOne<OpportunityRobotic, $this>
     */
    public function robotic(): HasOne
    {
        return $this->hasOne(OpportunityRobotic::class);
    }

    /**
     * Opportunities the user may see (section 3.2): owned within their scope, or at
     * an account in the clusters they cover. National roles see all.
     *
     * @param  Builder<Opportunity>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('opportunities.company', $user->company);

        if ($user->role === Role::Dealer) {
            $query->whereRaw('1 = 0');

            return;
        }

        $owners = $user->dataScope();
        $clusters = $user->territoryClusterIds();

        if ($owners->isEverything() || $clusters === null) {
            return;
        }

        $query->where(fn (Builder $q) => $q
            ->whereIn('opportunities.owner_id', $owners->ownerIds)
            ->orWhereIn('opportunities.account_id', Account::query()->whereIn('cluster_id', $clusters)->select('id')));
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }
}
