<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dealer's service request on a unit (docs/SPEC.md section 12). Statuses: App\Domain\Dealers\DealerRequests.
 */
class ServiceRequest extends Model
{
    use DealerScoped;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['respond_by' => 'datetime'];
    }

    public function reference(): string
    {
        return 'SR-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function engineer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'engineer_id');
    }

    /**
     * @return HasMany<ServiceRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ServiceRequestEvent::class)->orderBy('id');
    }
}
