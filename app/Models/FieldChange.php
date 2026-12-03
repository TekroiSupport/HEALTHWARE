<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A change made on the field app offline, as it reached the server (docs/SPEC.md section 14).
 * Written only by App\Services\FieldSync.
 */
class FieldChange extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'result' => 'array',
            'made_at' => 'datetime',
        ];
    }
}
