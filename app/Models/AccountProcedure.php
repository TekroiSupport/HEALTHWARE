<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How many of a procedure a hospital does a month (docs/SPEC.md section 23.2).
 */
class AccountProcedure extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['per_month' => 'integer'];
    }
}
