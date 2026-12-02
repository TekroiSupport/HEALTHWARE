<?php

namespace App\Models;

use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Model;

/**
 * One discount band of a principal's policy (docs/SPEC.md section 4.3).
 */
class DiscountBand extends Model
{
    protected $table = 'principal_discount_bands';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['up_to_percent' => 'decimal:2', 'approver_role' => Role::class];
    }
}
