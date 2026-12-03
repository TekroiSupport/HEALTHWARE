<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DealerOrderLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2', 'mrp' => 'decimal:2', 'msp' => 'decimal:2', 'unit_price' => 'decimal:2', 'end_user_price' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<DealerOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(DealerOrder::class, 'dealer_order_id');
    }

    /**
     * @return HasMany<DealerOrderLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(DealerOrderLink::class);
    }
}
