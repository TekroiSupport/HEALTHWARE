<?php

namespace App\Models;

use App\Domain\Posting\QueueStatus;
use App\Sap\DocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One queued write to SAP (docs/SPEC.md section 6). Created only through App\Services\CrmQueue.
 *
 * @property DocumentType $doc_type
 * @property QueueStatus $status
 * @property array<string, mixed> $payload
 */
class QueueItem extends Model
{
    protected $table = 'crm_queue';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'doc_type' => DocumentType::class,
            'status' => QueueStatus::class,
            'payload' => 'array',
            'next_attempt_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<QueueItem, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(QueueItem::class, 'depends_on');
    }

    /**
     * Keys of the posted document, for jobs that depend on this one ({{parent.X}}).
     *
     * @return array<string, int|string>
     */
    public function sapKeys(): array
    {
        $keys = [$this->doc_type->keyProperty() => ctype_digit((string) $this->sap_key) ? (int) $this->sap_key : (string) $this->sap_key];
        if ($this->sap_docnum !== null) {
            $keys['DocNum'] = (int) $this->sap_docnum;
        }

        return $keys;
    }
}
