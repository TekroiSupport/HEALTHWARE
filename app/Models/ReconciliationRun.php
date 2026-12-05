<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One night's check of the CRM's postings against SAP (docs/SPEC.md section 6).
 */
class ReconciliationRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ran_at' => 'datetime'];
    }

    /** @return HasMany<ReconciliationIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(ReconciliationIssue::class);
    }
}
