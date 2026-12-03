<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quantity of a dealer order line serving an end-user PO line (section 12).
 */
class DealerOrderLink extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<DealerOrderLine, $this>
     */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(DealerOrderLine::class, 'dealer_order_line_id');
    }

    /**
     * @return BelongsTo<EndUserPoLine, $this>
     */
    public function poLine(): BelongsTo
    {
        return $this->belongsTo(EndUserPoLine::class, 'end_user_po_line_id');
    }
}
