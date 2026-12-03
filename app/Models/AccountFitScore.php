<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A hospital's fit for a principal under that principal's current rule (section 23.2).
 * Written only by App\Services\FitScores.
 */
class AccountFitScore extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reasons' => 'array', 'score' => 'integer'];
    }
}
