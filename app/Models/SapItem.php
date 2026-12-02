<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The CRM's copy of a SAP item (docs/SPEC.md section 2.1): MRP, MSP, cost.
 * Cost is for the NSM's screens only and is never sent to anyone else.
 */
class SapItem extends Model
{
    protected $primaryKey = 'item_code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['cost'];

    protected function casts(): array
    {
        return ['mrp' => 'decimal:2', 'msp' => 'decimal:2', 'cost' => 'decimal:2', 'gst_rate' => 'integer', 'is_ultrasound' => 'boolean', 'active' => 'boolean'];
    }
}
