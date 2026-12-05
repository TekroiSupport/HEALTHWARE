<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A difference the nightly reconciliation found (docs/SPEC.md section 6).
 */
class ReconciliationIssue extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['crm_total' => 'float', 'sap_total' => 'float'];
    }

    /** @return BelongsTo<QueueItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(QueueItem::class, 'queue_item_id');
    }
}
