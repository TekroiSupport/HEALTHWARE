<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cases an installed unit (a SAP equipment card) did in a month (docs/SPEC.md section 23.7).
 */
class EquipmentUsage extends Model
{
    protected $table = 'equipment_usage';

    protected $guarded = ['id'];
}
