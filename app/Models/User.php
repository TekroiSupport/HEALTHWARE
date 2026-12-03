<?php

namespace App\Models;

use App\Domain\Identity\DataScope;
use App\Domain\Identity\Hierarchy;
use App\Domain\Identity\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property Role $role
 * @property list<string>|null $approver_roles
 */
#[Fillable([
    'name', 'email', 'password', 'role', 'approver_roles', 'manager_id', 'mobile',
    'sap_slp_code', 'dealer_card_code', 'company', 'active', 'notify_email', 'notify_whatsapp', 'digest',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** New people get the daily digest until they switch it off (docs/SPEC.md section 17). */
    protected $attributes = ['digest' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'approver_roles' => 'array',
            'active' => 'boolean',
            'notify_email' => 'boolean',
            'notify_whatsapp' => 'boolean',
            'digest' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function reports(): HasMany
    {
        return $this->hasMany(User::class, 'manager_id');
    }

    /**
     * Regions an RM covers.
     *
     * @return BelongsToMany<Region, $this>
     */
    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class);
    }

    /**
     * Clusters a Sales Exec or Clinical Apps engineer covers.
     *
     * @return BelongsToMany<Cluster, $this>
     */
    public function clusters(): BelongsToMany
    {
        return $this->belongsToMany(Cluster::class);
    }

    /**
     * The clusters whose accounts this user may see (docs/SPEC.md section 3.2):
     * an RM's are all clusters of their regions; an Exec's or engineer's are their
     * own; null means every cluster (national roles); a dealer has none.
     *
     * @return list<int>|null
     */
    public function territoryClusterIds(): ?array
    {
        return match ($this->role) {
            Role::Rm => Cluster::whereIn('region_id', $this->regions()->pluck('regions.id'))->pluck('id')->sort()->values()->all(),
            Role::Exec, Role::ClinicalApps => $this->clusters()->pluck('clusters.id')->sort()->values()->all(),
            Role::Dealer => [],
            default => null,
        };
    }

    /**
     * Whether the user holds an approver role, as primary role or as an extra one.
     */
    public function hasRole(Role $role): bool
    {
        return $this->role === $role || in_array($role->value, $this->approver_roles ?? [], true);
    }

    /**
     * The owners whose records this user may see (docs/SPEC.md section 3.2).
     */
    public function dataScope(): DataScope
    {
        return DataScope::for($this->id, $this->role, self::hierarchy());
    }

    /**
     * The whole reporting line, read fresh each time (a few hundred rows at most),
     * so a long-running worker never acts on a stale one.
     */
    public static function hierarchy(): Hierarchy
    {
        return new Hierarchy(
            self::query()->get(['id', 'role', 'manager_id'])
                ->mapWithKeys(fn (User $u) => [$u->id => ['role' => $u->role, 'manager' => $u->manager_id]])
                ->all(),
        );
    }
}
