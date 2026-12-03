<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A delivered serial given to an end-user PO line of the dealer order it came on (section 12).
 */
class SerialAllocation extends Model
{
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<EndUserPoLine, $this>
     */
    public function poLine(): BelongsTo
    {
        return $this->belongsTo(EndUserPoLine::class, 'end_user_po_line_id');
    }

    /**
     * @return BelongsTo<DealerOrder, $this>
     */
    public function dealerOrder(): BelongsTo
    {
        return $this->belongsTo(DealerOrder::class);
    }
}
