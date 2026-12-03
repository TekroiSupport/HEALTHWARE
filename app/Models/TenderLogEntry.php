<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pre-bid query, a competitor's representation or a corrigendum on a tender (section 23.4).
 */
class TenderLogEntry extends Model
{
    protected $table = 'tender_log';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['logged_on' => 'date', 'response_due_on' => 'date'];
    }
}
