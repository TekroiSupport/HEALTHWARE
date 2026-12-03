<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The installation of one delivered unit, with its report (section 12). Its equipment card in
 * SAP is updated through the queue.
 */
class Installation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['installed_on' => 'date'];
    }

    public function reference(): string
    {
        return 'IR-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<QueueItem, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(QueueItem::class, 'queue_item_id');
    }
}
