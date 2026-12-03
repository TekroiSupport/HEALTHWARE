<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A robotic case done at a Toumai site, with the instruments it used.
 */
class ToumaiCase extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['done_on' => 'date'];
    }

    /**
     * @return BelongsToMany<ToumaiInstrument, $this>
     */
    public function instruments(): BelongsToMany
    {
        return $this->belongsToMany(ToumaiInstrument::class, 'toumai_case_instruments');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function by(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}
