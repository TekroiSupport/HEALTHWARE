<?php

namespace App\Domain\Accounts;

/**
 * Indian states and union territories with the codes HWPL's SAP uses (OCST, Country IN)
 * and their GST state codes (docs/SPEC.md section 19).
 *
 * The SAP codes are HWPL's own (TS for Telangana, KT for Karnataka, RAJ for Rajasthan).
 * Entries in SAP's list that are cities or other countries (Allahabad, Jaipur, Dubai...)
 * are left out, as is ND, an old second code for Delhi (DL is the one in use).
 * GST codes are the official ones; SAP has 71 for Tripura and 77 for Port Blair, which
 * the GSTIN check here does not follow.
 *
 * Pure.
 */
final class IndianState
{
    /** SAP code => [name, GST state code] */
    public const ALL = [
        'AP' => ['Andhra Pradesh', '37'], 'AR' => ['Arunachal Pradesh', '12'], 'ASS' => ['Assam', '18'],
        'BI' => ['Bihar', '10'], 'CH' => ['Chandigarh', '04'], 'CT' => ['Chhattisgarh', '22'], 'DL' => ['Delhi', '07'],
        'GOA' => ['Goa', '30'], 'GUJ' => ['Gujarat', '24'], 'HR' => ['Haryana', '06'], 'HP' => ['Himachal Pradesh', '02'],
        'J&K' => ['Jammu & Kashmir', '01'], 'JD' => ['Jharkhand', '20'], 'KT' => ['Karnataka', '29'], 'KL' => ['Kerala', '32'],
        'MP' => ['Madhya Pradesh', '23'], 'MH' => ['Maharashtra', '27'], 'MNP' => ['Manipur', '14'], 'MG' => ['Meghalaya', '17'],
        'MIZ' => ['Mizoram', '15'], 'NAG' => ['Nagaland', '13'], 'OR' => ['Odisha', '21'], 'PON' => ['Puducherry', '34'],
        'PUN' => ['Punjab', '03'], 'RAJ' => ['Rajasthan', '08'], 'SK' => ['Sikkim', '11'], 'TN' => ['Tamil Nadu', '33'],
        'TS' => ['Telangana', '36'], 'TR' => ['Tripura', '16'], 'UP' => ['Uttar Pradesh', '09'], 'UT' => ['Uttarakhand', '05'],
        'WB' => ['West Bengal', '19'],
    ];

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::ALL[$code]);
    }

    public static function name(?string $code): ?string
    {
        return self::ALL[$code][0] ?? null;
    }

    /**
     * The SAP code for a state written out ("Telangana", "tamil nadu"), or null.
     */
    public static function fromName(?string $name): ?string
    {
        $want = strtolower(trim((string) $name));
        foreach (self::ALL as $code => [$label]) {
            if (strtolower($label) === $want || strtolower($code) === $want) {
                return $code;
            }
        }

        return $want === 'orissa' ? 'OR' : ($want === 'new delhi' ? 'DL' : null);
    }

    /**
     * A GSTIN starts with its state's GST code: it must match the state chosen.
     */
    public static function gstinMatches(string $gstin, ?string $code): bool
    {
        return self::exists($code) && str_starts_with($gstin, self::ALL[$code][1]);
    }

    /**
     * The state a GSTIN belongs to, from its first two digits.
     */
    public static function fromGstin(?string $gstin): ?string
    {
        foreach (self::ALL as $code => [, $gst]) {
            if ($gstin !== null && str_starts_with($gstin, $gst)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    public static function options(): array
    {
        $out = array_map(fn ($code, $v) => ['code' => $code, 'label' => $v[0]], array_keys(self::ALL), self::ALL);
        usort($out, fn ($a, $b) => strcmp($a['label'], $b['label']));

        return $out;
    }
}
