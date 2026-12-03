<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One clause of a tender's compliance matrix (section 23.4).
 */
class TenderClause extends Model
{
    protected $guarded = ['id'];

    /**
     * @return BelongsTo<LibraryItem, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LibraryItem::class, 'source_library_item_id');
    }
}
