<?php

namespace App\Models;

use App\Domain\Demos\DemoFlow;
use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A demo booking (docs/SPEC.md section 11). Changed only through App\Services\Demos.
 */
class Demo extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'booked_ends_on' => 'date',
            'extension_to' => 'date',
            'returned_on' => 'date',
            'approved_at' => 'datetime',
            'waiting_since' => 'datetime',
            'escalated_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'at_site_at' => 'datetime',
            'feedback_at' => 'datetime',
            'closed_at' => 'datetime',
            'feedback_score' => 'decimal:1',
        ];
    }

    public function statusLabel(): string
    {
        return DemoFlow::label($this->status);
    }

    /**
     * Waiting for the Demo Approver: a new request or an extension.
     */
    public function waitsForApprover(): bool
    {
        return $this->status === DemoFlow::REQUESTED || $this->extension_to !== null;
    }

    /**
     * As DemoAvailability takes a booking.
     *
     * @return array<string, mixed>
     */
    public function asBooking(): array
    {
        return [
            'id' => $this->id,
            'no' => $this->demo_no,
            'status' => $this->status,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'returned_on' => $this->returned_on?->toDateString(),
            'holder' => $this->requester?->name ?? '',
            'location' => $this->account?->name ?? '',
        ];
    }

    /**
     * Who sees a demo: those who see its requester or its opportunity's owner, the engineer
     * on it, and everyone in the demo chain (Demo Approver, Warehouse, Regulatory).
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('demos.company', $user->company);

        if ($user->role === Role::Dealer) {
            $query->whereRaw('1 = 0');

            return;
        }

        $owners = $user->dataScope();
        if ($owners->isEverything() || $user->hasRole(Role::DemoApprover) || $user->hasRole(Role::Warehouse) || $user->hasRole(Role::Regulatory)) {
            return;
        }

        $query->where(fn (Builder $q) => $q
            ->whereIn('demos.requested_by', $owners->ownerIds)
            ->orWhereIn('demos.opportunity_id', Opportunity::query()->whereIn('owner_id', $owners->ownerIds)->select('id'))
            ->orWhere('demos.cae_id', $user->id));
    }

    /**
     * @return BelongsTo<Opportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<DemoUnit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(DemoUnit::class, 'unit_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function engineer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cae_id');
    }

    /**
     * @return HasMany<DemoLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(DemoLine::class);
    }

    /**
     * @return HasMany<DemoFeedbackAnswer, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(DemoFeedbackAnswer::class);
    }

    /**
     * @return HasMany<DemoEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(DemoEvent::class);
    }
}
