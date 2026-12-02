<?php

namespace App\Models;

use App\Domain\Quotations\QuoteCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of an opportunity's quotation (docs/SPEC.md section 9.1).
 * Statuses: DRAFT → (submitted for approval in the next module) → APPROVED → ISSUED.
 *
 * @property QuoteCategory $category
 */
class QuoteVersion extends Model
{
    public const DRAFT = 'DRAFT';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'category' => QuoteCategory::class,
            'route' => 'array',
            'total_mrp' => 'decimal:2',
            'total_net' => 'decimal:2',
            'valid_until' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Opportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /**
     * @return HasMany<QuoteLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(QuoteLine::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function categoryLabel(): string
    {
        return $this->category->label($this->dq_sequence);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::DRAFT => 'Draft',
            default => ucfirst(strtolower(str_replace('_', ' ', $this->status))),
        };
    }

    /**
     * Versions the user may see: those of opportunities the user may see.
     *
     * @param  Builder<QuoteVersion>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('opportunity_id', Opportunity::query()->visibleTo($user)->select('opportunities.id'));
    }
}
