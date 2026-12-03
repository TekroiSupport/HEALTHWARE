<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EndUserPoLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2', 'unit_price' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<EndUserPo, $this>
     */
    public function po(): BelongsTo
    {
        return $this->belongsTo(EndUserPo::class, 'end_user_po_id');
    }

    /**
     * @return HasMany<DealerOrderLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(DealerOrderLink::class);
    }
}
