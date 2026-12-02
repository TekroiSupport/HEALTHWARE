<?php

namespace App\Models;

use App\Domain\Demos\DemoAvailability;
use App\Domain\Demos\DemoFlow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A demo unit, booked by serial number (docs/SPEC.md sections 4.2, 11.1).
 */
class DemoUnit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_ultrasound' => 'boolean', 'active' => 'boolean', 'cost_per_demo' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return HasMany<Demo, $this>
     */
    public function demos(): HasMany
    {
        return $this->hasMany(Demo::class, 'unit_id');
    }

    /**
     * The bookings that can still hold the unit, as DemoAvailability takes them:
     * not rejected or cancelled, and not long past.
     *
     * @return list<array<string, mixed>>
     */
    public function bookings(): array
    {
        return $this->demos()
            ->whereIn('status', DemoFlow::HOLDING)
            ->where('ends_on', '>=', now()->subDays(120)->toDateString())
            ->with('requester:id,name', 'account:id,name')
            ->orderBy('starts_on')->limit(200)->get()
            ->map(fn (Demo $d) => $d->asBooking())->all();
    }

    /**
     * What the unit is doing today, with who holds it and when it is next free.
     *
     * @param  list<array<string, mixed>>|null  $bookings
     * @return array{code: string, label: string, holder: string|null, demoId: int|null, nextFree: string, bookedFrom: string|null, overdue: bool}
     */
    public function state(?array $bookings = null): array
    {
        $today = now()->toDateString();
        $bookings ??= $this->bookings();
        $holding = null;
        $upcoming = null;
        $overdue = false;
        foreach ($bookings as $b) {
            $gone = in_array($b['status'], [DemoFlow::DISPATCHED, DemoFlow::AT_SITE], true) && ($b['returned_on'] ?? null) === null;
            // a unit that has left is out whatever the dates say: early dispatch, or late return
            if ($gone || ($b['starts_on'] <= $today && DemoAvailability::blockedUntil($b) >= $today)) {
                $holding = $gone || ! in_array($holding['status'] ?? null, [DemoFlow::DISPATCHED, DemoFlow::AT_SITE], true) ? $b : $holding;
            } elseif ($b['starts_on'] > $today && ($upcoming === null || $b['starts_on'] < $upcoming['starts_on'])) {
                $upcoming = $b;
            }
            $overdue = $overdue || (in_array($b['status'], [DemoFlow::DISPATCHED, DemoFlow::AT_SITE], true) && DemoAvailability::overdue($b, $today));
        }
        $out = in_array($holding['status'] ?? null, [DemoFlow::DISPATCHED, DemoFlow::AT_SITE], true);

        [$code, $label] = match (true) {
            ! $this->active => ['RETIRED', 'Retired'],
            $this->condition === 'NEEDS_SERVICE' => ['SERVICE', 'Needs service'],
            $out => ['OUT', 'On demo'],
            $holding !== null => ['BOOKED', 'Booked'],
            default => ['FREE', 'Available'],
        };

        return [
            'code' => $code,
            'label' => $label,
            'holder' => $holding['holder'] ?? null,
            'demoId' => $holding['id'] ?? null,
            'nextFree' => DemoAvailability::nextFree($this->is_ultrasound, 1, $bookings, $today),
            'bookedFrom' => $upcoming['starts_on'] ?? null,
            'overdue' => $overdue,
        ];
    }
}
