<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One item of a demo's bill of material.
 */
class DemoLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2'];
    }
}
