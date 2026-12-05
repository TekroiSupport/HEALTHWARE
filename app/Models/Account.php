<?php

namespace App\Models;

use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hospital, clinic or other customer (docs/SPEC.md section 8.1).
 */
class Account extends Model
{
    protected $guarded = ['id', 'company', 'created_by', 'sap_card_code'];

    protected function casts(): array
    {
        return ['beds' => 'integer', 'ots' => 'integer', 'sap_linked_at' => 'datetime', 'verified_at' => 'datetime', 'site_token_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsToMany<Doctor, $this>
     */
    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class)->withPivot(['is_primary', 'designation'])->withTimestamps();
    }

    /**
     * @return HasMany<AccountDepartment, $this>
     */
    public function departments(): HasMany
    {
        return $this->hasMany(AccountDepartment::class);
    }

    /**
     * Procedures per month, for the Universe (section 23.2).
     *
     * @return HasMany<AccountProcedure, $this>
     */
    public function procedures(): HasMany
    {
        return $this->hasMany(AccountProcedure::class);
    }

    /**
     * Installed equipment, ours or a competitor's (section 23.2).
     *
     * @return HasMany<AccountInstall, $this>
     */
    public function installs(): HasMany
    {
        return $this->hasMany(AccountInstall::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * @return HasMany<AccountFitScore, $this>
     */
    public function fitScores(): HasMany
    {
        return $this->hasMany(AccountFitScore::class);
    }

    /**
     * Accounts the user may see (section 3.2): those owned within their scope, plus
     * every account in the clusters they cover. National roles see all of their
     * company's accounts; dealers see none here.
     *
     * @param  Builder<Account>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('accounts.company', $user->company);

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
            ->whereIn('accounts.owner_id', $owners->ownerIds)
            ->orWhereIn('accounts.cluster_id', $clusters));
    }

    /**
     * Moving an account to another cluster moves it between teams in every report,
     * so only an RM (within their regions) or the NSM may do it (section 3.3).
     */
    public static function mayChangeCluster(User $user, Cluster $from, Cluster $to): bool
    {
        return match ($user->role) {
            Role::Nsm => true,
            Role::Rm => in_array($from->id, $user->territoryClusterIds() ?? [], true)
                && in_array($to->id, $user->territoryClusterIds() ?? [], true),
            default => false,
        };
    }

    /**
     * @return HasMany<Opportunity, $this>
     */
    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }
}
