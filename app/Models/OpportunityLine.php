<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One BOM line on an opportunity: product, description and quantity (docs/SPEC.md section 7.3).
 */
class OpportunityLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2', 'unit_value' => 'decimal:2'];
    }
}
