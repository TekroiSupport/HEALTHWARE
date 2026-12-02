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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property Role $role
 * @property list<string>|null $approver_roles
 */
#[Fillable([
    'name', 'email', 'password', 'role', 'approver_roles', 'manager_id', 'mobile',
    'sap_slp_code', 'dealer_card_code', 'company', 'active',
])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_last_step'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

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
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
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
     * Whether the user holds an approver role, as primary role or as an extra one.
     */
    public function hasRole(Role $role): bool
    {
        return $this->role === $role || in_array($role->value, $this->approver_roles ?? [], true);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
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
