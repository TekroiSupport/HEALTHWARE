<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Equipment installed at a hospital: one of our principals', or a competitor's (section 23.2).
 */
class AccountInstall extends Model
{
    protected $guarded = ['id'];

    public function isCompetitor(): bool
    {
        return $this->principal_id === null;
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }
}
