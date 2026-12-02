<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PCPNDT clearance of a site (account), given by Regulatory (docs/SPEC.md section 11.2).
 */
class PcpndtClearance extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'cleared_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function clearedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cleared_by');
    }
}
