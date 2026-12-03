<?php

namespace App\Models;

use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Toumai site after the robotic sale (docs/SPEC.md section 23.5). Steps: App\Domain\Toumai\ToumaiRules.
 */
class ToumaiProgramme extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['survey' => 'array', 'first_case_on' => 'date', 'live_on' => 'date'];
    }

    public function reference(): string
    {
        return 'TM-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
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
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cae(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cae_id');
    }

    /**
     * @return HasMany<ToumaiStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ToumaiStep::class)->orderBy('id');
    }

    /**
     * @return HasMany<ToumaiInstrument, $this>
     */
    public function instruments(): HasMany
    {
        return $this->hasMany(ToumaiInstrument::class)->orderBy('name');
    }

    /**
     * @return HasMany<ToumaiCase, $this>
     */
    public function cases(): HasMany
    {
        return $this->hasMany(ToumaiCase::class)->orderByDesc('done_on')->orderByDesc('id');
    }

    /**
     * Programmes the user may see: the Exec's own and their team's (section 3.2), those of the
     * Clinical Apps engineer assigned; national roles see all.
     *
     * @param  Builder<ToumaiProgramme>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('toumai_programmes.company', $user->company);
        if ($user->role === Role::Dealer) {
            $query->whereRaw('1 = 0');

            return;
        }
        $scope = $user->dataScope();
        if ($scope->isEverything()) {
            return;
        }
        $query->where(fn (Builder $q) => $q->whereIn('toumai_programmes.owner_id', $scope->ownerIds)->orWhere('toumai_programmes.cae_id', $user->id));
    }
}
