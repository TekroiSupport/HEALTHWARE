<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A marketing event: conference, workshop, CME, exhibition... (docs/SPEC.md section 7.2).
 * Everyone in the company sees events; Marketing, RMs, the NSM and Sales Support manage them.
 */
class Event extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'products' => 'array', 'cost' => 'decimal:2'];
    }

    public function scopeOfCompany(Builder $query, string $company): void
    {
        $query->where('events.company', $company);
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * @return HasMany<Opportunity, $this>
     */
    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    /**
     * @return HasMany<LeadUpload, $this>
     */
    public function uploads(): HasMany
    {
        return $this->hasMany(LeadUpload::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dates(): string
    {
        return $this->starts_on->equalTo($this->ends_on)
            ? $this->starts_on->format('j M Y')
            : $this->starts_on->format('j M').' – '.$this->ends_on->format('j M Y');
    }
}
