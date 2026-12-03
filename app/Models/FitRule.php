<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A principal's fit rule, in versions; the newest applies (docs/SPEC.md section 23.2).
 */
class FitRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['factors' => 'array', 'effective_from' => 'date'];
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The rule in force for a principal: its newest version. */
    public static function current(int $principalId): ?self
    {
        return self::where('principal_id', $principalId)->orderByDesc('version')->first();
    }
}
