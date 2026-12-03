<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's plan of visits for one week (docs/SPEC.md sections 14 and 23.7).
 * Changed only through App\Services\Visits.
 */
class VisitPlan extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function visits(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /**
     * Plans the user may see: their own and those of the people in their scope (section 3.2).
     *
     * @param  Builder<VisitPlan>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $scope = $user->dataScope();
        $query->where('visit_plans.company', $user->company);
        if (! $scope->isEverything()) {
            $query->whereIn('visit_plans.owner_id', $scope->ownerIds);
        }
    }
}
