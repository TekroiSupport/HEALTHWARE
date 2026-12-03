<?php

namespace App\Models;

use App\Domain\Library\LibraryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Library item (docs/SPEC.md section 23.6): one document or video in its versions.
 * Changed only through App\Services\Library.
 */
class LibraryItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['languages' => 'array', 'retired_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<LibraryVersion, $this>
     */
    public function current(): BelongsTo
    {
        return $this->belongsTo(LibraryVersion::class, 'current_version_id');
    }

    /**
     * @return HasMany<LibraryVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(LibraryVersion::class);
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Principal::class);
    }

    /**
     * @return HasMany<LibraryDownload, $this>
     */
    public function downloads(): HasMany
    {
        return $this->hasMany(LibraryDownload::class);
    }

    /**
     * Items of the types the user's role may see (section 23.6); retired ones only for those who keep the Library.
     *
     * @param  Builder<LibraryItem>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('library_items.company', $user->company)
            ->whereIn('library_items.type', LibraryAccess::typesFor($user->role) ?: ['-'])
            ->when(! LibraryAccess::mayManage($user->role), fn (Builder $q) => $q->whereNull('library_items.retired_at'));
    }
}
