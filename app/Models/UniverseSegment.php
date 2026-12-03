<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Universe filter set the user saved by name (docs/SPEC.md section 23.2).
 */
class UniverseSegment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['filters' => 'array'];
    }
}
