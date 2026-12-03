<?php

namespace App\Domain\Dealers;

/**
 * What a dealer reports to Healthware from the portal: secondary sales and service requests
 * (docs/SPEC.md section 12). Pure.
 */
final class DealerRequests
{
    public const SUBMITTED = 'SUBMITTED';

    public const VERIFIED = 'VERIFIED';

    public const REJECTED = 'REJECTED';

    public const OPEN = 'OPEN';

    public const IN_PROGRESS = 'IN_PROGRESS';

    public const RESOLVED = 'RESOLVED';

    public const CLOSED = 'CLOSED';

    /**
     * Why a secondary sale cannot be recorded, or null. A serial-tracked item is reported one
     * unit at a time, with a serial SAP delivered to this dealer, and only once.
     *
     * @param  string|null  $serialOwner  the SAP customer the serial was delivered to, null when SAP has no such serial
     */
    public static function saleProblem(bool $serialTracked, ?string $serial, float $quantity, ?string $serialOwner, string $dealer, bool $reportedBefore): ?string
    {
        if ($quantity <= 0 || floor($quantity) != $quantity) {
            return 'Quantity must be a whole number above 0.';
        }
        if (! $serialTracked) {
            return null;
        }

        return match (true) {
            trim((string) $serial) === '' => 'This item is serial-tracked: give its serial.',
            $quantity !== 1.0 => 'Report a serial-tracked item one unit, one serial, at a time.',
            $serialOwner === null => 'SAP has no unit with this serial. Check it.',
            $serialOwner !== $dealer => 'This serial was not delivered to you.',
            $reportedBefore => 'This serial has been reported already.',
            default => null,
        };
    }

    /**
     * Moves of a service request: Healthware works it; the dealer closes it once resolved.
     *
     * @return list<string>
     */
    public static function serviceMoves(string $from, bool $byDealer): array
    {
        if ($byDealer) {
            return $from === self::RESOLVED ? [self::CLOSED, self::OPEN] : [];
        }

        return match ($from) {
            self::OPEN => [self::IN_PROGRESS, self::RESOLVED],
            self::IN_PROGRESS => [self::RESOLVED],
            self::RESOLVED => [self::CLOSED, self::IN_PROGRESS],
            default => [],
        };
    }

    /**
     * Why the move cannot be made, or null. Resolving needs what was done.
     */
    public static function serviceProblem(string $from, string $to, bool $byDealer, ?string $note): ?string
    {
        if (! in_array($to, self::serviceMoves($from, $byDealer), true)) {
            return 'This request cannot move from '.self::label($from).' to '.self::label($to).'.';
        }
        if ($to === self::RESOLVED && trim((string) $note) === '') {
            return 'Say what was done to resolve it.';
        }
        if ($byDealer && $to === self::OPEN && trim((string) $note) === '') {
            return 'Say what is still wrong.';
        }

        return null;
    }

    /**
     * Past its response time and not yet being worked on.
     */
    public static function overdue(string $status, string $respondBy, string $now): bool
    {
        return $status === self::OPEN && $now > $respondBy;
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::SUBMITTED => 'Waiting for verification',
            self::VERIFIED => 'Verified',
            self::REJECTED => 'Rejected',
            self::OPEN => 'Open',
            self::IN_PROGRESS => 'In progress',
            self::RESOLVED => 'Resolved',
            self::CLOSED => 'Closed',
            default => $status,
        };
    }
}
