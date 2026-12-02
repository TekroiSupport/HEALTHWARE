<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One rated question of a demo's customer feedback form.
 */
class DemoFeedbackAnswer extends Model
{
    public $timestamps = false;

    protected $table = 'demo_feedback';

    protected $guarded = ['id'];
}
