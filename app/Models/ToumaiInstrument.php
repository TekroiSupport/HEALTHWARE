<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A Toumai instrument at a site, with a limited number of uses.
 */
class ToumaiInstrument extends Model
{
    protected $guarded = ['id'];

    /**
     * @return BelongsToMany<ToumaiCase, $this>
     */
    public function cases(): BelongsToMany
    {
        return $this->belongsToMany(ToumaiCase::class, 'toumai_case_instruments');
    }
}
