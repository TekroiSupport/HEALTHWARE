<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Library file opened by a user, or through a link shared with a doctor (section 23.6).
 */
class LibraryDownload extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];
}
