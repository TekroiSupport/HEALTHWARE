<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Another bidder's price and rank at a tender's financial opening (section 23.4).
 */
class TenderBid extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price' => 'float', 'rank' => 'integer'];
    }
}
