<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The robotic fields of a robotic opportunity (docs/SPEC.md section 7.4).
 */
class OpportunityRobotic extends Model
{
    protected $guarded = ['id', 'opportunity_id'];

    protected function casts(): array
    {
        return [
            'hotspot' => 'boolean',
            'competition' => 'array',
            'surgeon_discussion_on' => 'date',
            'conviction_on' => 'date',
            'conviction_confirmed_at' => 'datetime',
            'nego_surgeon_on' => 'date',
            'nego_purchase_on' => 'date',
            'nego_finance_on' => 'date',
            'probability' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function leader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'leader_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conviction_confirmed_by');
    }
}
