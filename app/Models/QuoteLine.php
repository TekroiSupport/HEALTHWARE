<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of a quotation version. MRP, MSP and cost are frozen when the line is added
 * (docs/SPEC.md section 9.1). MSP and cost never go on the printed quotation.
 */
class QuoteLine extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['cost'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2', 'mrp' => 'decimal:2', 'msp' => 'decimal:2', 'cost' => 'decimal:2',
            'discount_percent' => 'decimal:2', 'net_unit' => 'decimal:2', 'net_total' => 'decimal:2', 'below_msp_percent' => 'decimal:2',
        ];
    }
}
