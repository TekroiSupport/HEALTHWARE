<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Training a Clinical Apps engineer gave, or will give, at a customer site (section 23.7).
 */
class CaeTraining extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['trained_on' => 'date', 'certificates' => 'boolean'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }
}
