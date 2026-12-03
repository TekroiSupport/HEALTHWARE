<?php

namespace App\Domain\Dealers;

/**
 * Serials delivered in SAP: allocating them to end users and recording their installation
 * (docs/SPEC.md section 12). Pure.
 */
final class SerialRules
{
    /**
     * Why a delivered serial cannot go to the end-user PO line, or null. A dealer order line
     * serves an end-user PO line only up to the quantity linked between them.
     *
     * @param  float  $linked  quantity of this dealer order linked to the end-user PO line, for the serial's item
     * @param  float  $allocated  serials of this dealer order already allocated to that line
     */
    public static function allocationProblem(string $serialItem, string $poLineItem, float $linked, float $allocated, bool $serialTaken): ?string
    {
        return match (true) {
            $serialTaken => 'This serial is allocated already.',
            $serialItem !== $poLineItem => 'The serial is of another item.',
            $linked <= 0 => 'This end-user PO is not linked to the order for this item.',
            $allocated >= $linked => sprintf('All %s linked to this end-user PO have serials.', self::qty($linked)),
            default => null,
        };
    }

    /**
     * Why the installation cannot be recorded, or null.
     */
    public static function installationProblem(string $deliveredOn, string $installedOn, string $today, bool $installed): ?string
    {
        return match (true) {
            $installed => 'This unit is recorded as installed already.',
            $installedOn > $today => 'The installation date cannot be in the future.',
            $installedOn < $deliveredOn => 'The installation date is before the delivery ('.date('d M Y', strtotime($deliveredOn)).').',
            default => null,
        };
    }

    /**
     * A placeholder typed instead of a real serial (".-", "1", "1---"): shown, so it gets corrected in SAP.
     */
    public static function looksLikePlaceholder(?string $serial): bool
    {
        $s = trim((string) $serial);

        return $s === '' || preg_match('/^[\d.\-]{1,4}$/', $s) === 1 || preg_match('/^[^A-Za-z0-9]+$/', $s) === 1;
    }

    private static function qty(float $q): string
    {
        return rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
    }
}
