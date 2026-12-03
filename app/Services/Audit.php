<?php

namespace App\Services;

use App\Domain\Audit\AuditDiff;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes the audit log (docs/SPEC.md section 23.8): who changed what, when, old and new.
 */
final class Audit
{
    /**
     * Record a change. Nothing is written when nothing changed (unless it is an event with no
     * fields, such as a password reset).
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function record(User $by, string $action, string $kind, Model|string $target, array $old = [], array $new = [], bool $always = false): ?AuditLog
    {
        $diff = AuditDiff::changes($old, $new);
        if (! $always && $diff['old'] === [] && $diff['new'] === []) {
            return null;
        }

        return AuditLog::create([
            'company' => $by->company, 'user_id' => $by->id, 'action' => $action, 'kind' => $kind,
            'target_type' => $target instanceof Model ? class_basename($target) : null,
            'target_id' => $target instanceof Model ? $target->getKey() : null,
            'target_label' => mb_substr($target instanceof Model ? (string) ($target->getAttribute('name') ?? $target->getAttribute('label') ?? '#'.$target->getKey()) : $target, 0, 200),
            'old' => $diff['old'] ?: null, 'new' => $diff['new'] ?: null,
        ]);
    }
}
