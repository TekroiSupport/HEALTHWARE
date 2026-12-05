<?php

namespace App\Models;

use App\Domain\Doctors\ConsentLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A doctor (HCP). One doctor can work at many hospitals; one of them is primary
 * (docs/SPEC.md section 8.1).
 */
class Doctor extends Model
{
    protected $guarded = ['id', 'company', 'created_by'];

    /**
     * @return BelongsToMany<Account, $this>
     */
    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class)->withPivot(['is_primary', 'designation'])->withTimestamps();
    }

    /**
     * @return HasMany<DoctorConsent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(DoctorConsent::class);
    }

    public function primaryAccount(): ?Account
    {
        return $this->accounts->firstWhere('pivot.is_primary', true) ?? $this->accounts->first();
    }

    /**
     * @return array<string, array{granted: bool, since: \DateTimeInterface|null}>
     */
    public function consentNow(): array
    {
        return ConsentLedger::current($this->consents->map(fn (DoctorConsent $c) => [
            'id' => $c->id, 'channel' => $c->channel, 'granted' => $c->granted, 'recorded_at' => $c->recorded_at,
        ]));
    }

    /**
     * Doctors the user may see: those working at an account the user may see (section 3.2).
     *
     * @param  Builder<Doctor>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('doctors.company', $user->company)
            ->whereHas('accounts', fn (Builder $q) => $q->visibleTo($user));
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /**
     * @return HasMany<Opportunity, $this>
     */
    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }
}
