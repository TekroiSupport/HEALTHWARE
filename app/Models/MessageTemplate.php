<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message HWPL has approved for sending by email or WhatsApp (docs/SPEC.md section 17).
 */
class MessageTemplate extends Model
{
    protected $guarded = ['id', 'company'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'approved_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public static function active(string $company, string $code): ?self
    {
        return self::where('company', $company)->where('code', $code)->where('active', true)->first();
    }

    /**
     * @return array{channel: string, purpose: string, active: bool}
     */
    public function rule(): array
    {
        return ['channel' => $this->channel, 'purpose' => $this->purpose, 'active' => $this->active];
    }
}
