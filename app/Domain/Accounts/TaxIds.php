<?php

namespace App\Domain\Accounts;

/**
 * GSTIN and PAN checks for a customer creation request (docs/SPEC.md section 8.2, step 3):
 * format and, for the GSTIN, its check character. Pure.
 */
final class TaxIds
{
    private const CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** The 4th character of a PAN: who holds it. */
    private const HOLDERS = 'PCHFATBLJG';

    public static function panValid(?string $pan): bool
    {
        return $pan !== null && preg_match('/^[A-Z]{3}['.self::HOLDERS.'][A-Z]\d{4}[A-Z]$/', $pan) === 1;
    }

    /**
     * Format, state code 01–38 or 97, the PAN inside it, and the check character.
     */
    public static function gstinValid(?string $gstin): bool
    {
        if ($gstin === null || preg_match('/^(\d{2})([A-Z0-9]{10})(\d|[A-Z])Z([A-Z0-9])$/', $gstin, $m) !== 1) {
            return false;
        }
        $state = (int) $m[1];
        if (($state < 1 || $state > 38) && $state !== 97) {
            return false;
        }
        if (! self::panValid($m[2])) {
            return false;
        }

        return self::checkChar(substr($gstin, 0, 14)) === $gstin[14];
    }

    /**
     * The GSTIN check character: weights 1 and 2 alternately, base 36.
     */
    public static function checkChar(string $first14): string
    {
        $sum = 0;
        foreach (str_split($first14) as $i => $c) {
            $p = strpos(self::CHARS, $c) * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($p, 36) + $p % 36;
        }

        return self::CHARS[(36 - $sum % 36) % 36];
    }

    /**
     * A GSTIN contains the holder's PAN (characters 3 to 12).
     */
    public static function panOfGstin(string $gstin): string
    {
        return substr($gstin, 2, 10);
    }
}
