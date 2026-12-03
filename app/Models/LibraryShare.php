<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Library item sent to a doctor with consent, as a link that expires (section 23.6).
 */
class LibraryShare extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<LibraryItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(LibraryItem::class, 'library_item_id');
    }

    /**
     * @return BelongsTo<LibraryVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(LibraryVersion::class, 'library_version_id');
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * @return HasMany<LibraryDownload, $this>
     */
    public function downloads(): HasMany
    {
        return $this->hasMany(LibraryDownload::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sharer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }
}
