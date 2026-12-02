<?php

namespace App\Domain\Demos;

/**
 * PCPNDT clearance for an ultrasound demo (docs/SPEC.md section 11.2, step 4).
 *
 * The documents are kept per site (the account). A clearance is valid until a date;
 * while it covers a demo's last day, later demos and deliveries at the site reuse it.
 *
 * Pure.
 */
final class Pcpndt
{
    /**
     * Whether a clearance on file covers a demo ending on $demoEnd.
     */
    public static function covers(?string $validUntil, string $demoEnd): bool
    {
        return $validUntil !== null && $validUntil >= $demoEnd;
    }

    /**
     * What stops Regulatory clearing it, as plain sentences.
     *
     * @param  array<string, string>  $required  code => label of every document needed
     * @param  list<string>  $present  codes with at least one file
     * @return list<string>
     */
    public static function clearProblems(array $required, array $present, ?string $validUntil, string $demoEnd, string $today): array
    {
        $out = [];
        $missing = array_diff_key($required, array_flip($present));
        if ($missing !== []) {
            $out[] = 'Upload: '.implode(', ', $missing).'.';
        }
        if ($validUntil === null) {
            $out[] = 'Give the date the registration is valid until.';
        } elseif ($validUntil < $today) {
            $out[] = 'The registration has expired.';
        } elseif ($validUntil < $demoEnd) {
            $out[] = 'The registration must be valid until the demo ends ('.date('j M Y', strtotime($demoEnd)).').';
        }

        return $out;
    }
}
