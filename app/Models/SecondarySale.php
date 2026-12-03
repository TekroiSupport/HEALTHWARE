<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dealer's sale to a hospital, verified by Healthware (docs/SPEC.md section 12).
 */
class SecondarySale extends Model
{
    use DealerScoped;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sold_on' => 'date', 'quantity' => 'decimal:2', 'value' => 'decimal:2', 'decided_at' => 'datetime'];
    }

    public function reference(): string
    {
        return 'SS-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
