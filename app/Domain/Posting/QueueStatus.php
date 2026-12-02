<?php

namespace App\Domain\Posting;

/**
 * Where a queued SAP posting stands (docs/SPEC.md section 6).
 */
enum QueueStatus: string
{
    case Pending = 'pending';
    case Posting = 'posting';
    case Posted = 'posted';
    case Failed = 'failed';

    /**
     * Allowed moves. A failed job goes back to pending only when someone re-posts it.
     */
    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Pending => $to === self::Posting,
            self::Posting => in_array($to, [self::Posted, self::Failed, self::Pending], true),
            self::Failed => $to === self::Pending,
            self::Posted => false,
        };
    }

    /**
     * What store users see. No SAP words on screens (CLAUDE.md rule 13).
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending, self::Posting => 'Not yet posted',
            self::Posted => 'Posted',
            self::Failed => 'Failed',
        };
    }
}
