<?php

namespace App\Models;

use App\Domain\Activities\ActivityRules;
use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A call, visit, meeting, follow-up, demo or other customer-facing activity
 * (docs/SPEC.md section 14). Changed only through App\Services\Activities.
 */
class Activity extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'follow_up_on' => 'date',
            'completed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    public function isOverdue(): bool
    {
        return ActivityRules::isOverdue($this->status, $this->starts_at->format('Y-m-d H:i:s'), now()->format('Y-m-d H:i:s'));
    }

    public function statusLabel(): string
    {
        return ActivityRules::label($this->status, $this->isOverdue());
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
     * @return BelongsTo<Opportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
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
     * Activities the user may see (section 3.2): owned within their scope, or at an
     * account in the clusters they cover. National roles see all.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('activities.company', $user->company);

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
            ->whereIn('activities.owner_id', $owners->ownerIds)
            ->orWhereIn('activities.account_id', Account::query()->whereIn('cluster_id', $clusters)->select('id')));
    }

    /**
     * What the activity is about, for lists: "Dr. Kavitha Reddy · Sunrise".
     */
    public function about(): string
    {
        return collect([
            $this->doctor?->name ?? $this->lead?->contact_name,
            $this->account?->name ?? $this->lead?->hospital() ?? $this->opportunity?->title,
        ])->filter()->unique()->join(' · ');
    }
}
