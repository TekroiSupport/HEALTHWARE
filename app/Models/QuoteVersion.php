<?php

namespace App\Models;

use App\Domain\Identity\Role;
use App\Domain\Quotations\QuoteCategory;
use App\Domain\Quotations\QuoteWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of an opportunity's quotation (docs/SPEC.md section 9.1).
 * Statuses and moves: App\Domain\Quotations\QuoteWorkflow.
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
            'pending_role' => Role::class,
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'issued_at' => 'datetime',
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

    /**
     * @return HasMany<QuoteApproval, $this>
     */
    public function approvals(): HasMany
    {
        return $this->hasMany(QuoteApproval::class);
    }

    public function statusLabel(): string
    {
        return QuoteWorkflow::label($this->status, $this->pending_role);
    }

    /**
     * The route's steps as roles (with any NSM added by a forward).
     *
     * @return list<Role>
     */
    public function steps(): array
    {
        return array_map(fn (string $r) => Role::from($r), $this->route['steps'] ?? []);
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
