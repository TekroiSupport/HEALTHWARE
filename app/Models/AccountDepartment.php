<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A department of a hospital: specialty, beds, OTs, case volume, equipment (docs/SPEC.md section 8.1).
 */
#[Fillable(['specialty', 'beds', 'ots', 'cases', 'equipment'])]
class AccountDepartment extends Model
{
    protected function casts(): array
    {
        return ['beds' => 'integer', 'ots' => 'integer'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
