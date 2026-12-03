<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Clinical Apps engineer's skill with one principal's products (docs/SPEC.md section 23.7).
 */
class CaeSkill extends Model
{
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }
}
