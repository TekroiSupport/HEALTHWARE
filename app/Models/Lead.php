<?php

namespace App\Models;

use App\Domain\Identity\Role;
use App\Domain\Leads\LeadStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A lead (docs/SPEC.md section 7.1). Created and changed only through App\Services\Leads.
 *
 * @property LeadStatus $status
 */
class Lead extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'follow_up_on' => 'date',
            'assigned_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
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
     * @return HasMany<LeadHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(LeadHistory::class);
    }

    public function hospital(): ?string
    {
        return $this->account?->name ?? $this->hospital_name;
    }

    /**
     * Whether the profile is complete enough to mark the lead Profiled (section 7.1, step 5).
     */
    public function profileComplete(): bool
    {
        return $this->hospital() !== null
            && ($this->specialty !== null || $this->contact_role !== null)
            && $this->product_interest !== null
            && filled($this->requirement);
    }

    /**
     * Leads the user may see (section 3.2): owned within their scope, or in the
     * clusters they cover (which includes unassigned leads there). National roles
     * see all; dealers see none here (they get their own page with the dealer portal).
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('leads.company', $user->company);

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
            ->whereIn('leads.owner_id', $owners->ownerIds)
            ->orWhereIn('leads.cluster_id', $clusters));
    }
}
