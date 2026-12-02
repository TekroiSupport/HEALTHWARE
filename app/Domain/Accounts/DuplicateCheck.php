<?php

namespace App\Domain\Accounts;

use App\Domain\Identity\MobileNumber;

/**
 * "Search before create" for hospitals and other accounts (docs/SPEC.md section 8.1):
 * a new account is compared with existing CRM accounts (and SAP business partners,
 * once that cache exists) on GSTIN, phone, and name within the same city.
 *
 * Pure: the caller passes the candidates.
 */
final class DuplicateCheck
{
    /** Name similarity (0 to 1) at or above which two names in one city are "probably the same". */
    public const SIMILAR = 0.85;

    /** Words that do not tell two hospitals apart. */
    private const NOISE = [
        'the', 'pvt', 'private', 'ltd', 'limited', 'llp', 'and', 'of', 'dr',
        'hospital', 'hospitals', 'clinic', 'nursing', 'home', 'centre', 'center', 'institute',
        'multispeciality', 'multi', 'speciality', 'specialty', 'super', 'medical', 'sciences',
    ];

    /**
     * @param  array{name: string, city: string, gstin?: string|null, phones?: list<string|null>}  $new
     * @param  iterable<array{id: int|string, name: string, city: string, gstin?: string|null, phones?: list<string|null>}>  $existing
     * @return list<array{id: int|string, reasons: list<string>}> strongest first
     */
    public static function matches(array $new, iterable $existing): array
    {
        $newGstin = self::gstin($new['gstin'] ?? null);
        $newPhones = self::phones($new['phones'] ?? []);
        $newCity = self::city($new['city']);
        $newName = self::name($new['name']);

        $found = [];
        foreach ($existing as $row) {
            $reasons = [];

            if ($newGstin !== null && $newGstin === self::gstin($row['gstin'] ?? null)) {
                $reasons[] = 'Same GSTIN';
            }
            if ($newPhones !== [] && array_intersect($newPhones, self::phones($row['phones'] ?? [])) !== []) {
                $reasons[] = 'Same phone number';
            }
            if ($newCity !== '' && $newCity === self::city($row['city'])) {
                $similarity = self::similarity($newName, self::name($row['name']));
                if ($similarity >= 1.0) {
                    $reasons[] = 'Same name in the same city';
                } elseif ($similarity >= self::SIMILAR) {
                    $reasons[] = 'Similar name in the same city';
                }
            }

            if ($reasons !== []) {
                $found[] = ['id' => $row['id'], 'reasons' => $reasons];
            }
        }

        usort($found, fn ($a, $b) => count($b['reasons']) <=> count($a['reasons']));

        return $found;
    }

    /**
     * Lower case, no punctuation, no words that every hospital name has.
     * "The Sunrise Multispeciality Hospital Pvt. Ltd." → "sunrise".
     */
    public static function name(string $name): string
    {
        $name = mb_strtolower($name);
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? '';
        $words = array_filter(explode(' ', $name), fn ($w) => $w !== '' && ! in_array($w, self::NOISE, true));

        // nothing left (e.g. "City Hospital" minus noise is "city"): keep what there is
        return $words === [] ? trim($name) : implode(' ', $words);
    }

    public static function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }

        $longest = max(mb_strlen($a), mb_strlen($b));

        return 1 - levenshtein($a, $b) / $longest;
    }

    private static function city(string $city): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($city)) ?? '');
    }

    /**
     * A GSTIN is 15 characters; case and spaces do not matter.
     */
    public static function gstin(?string $gstin): ?string
    {
        $gstin = strtoupper(preg_replace('/\s+/', '', (string) $gstin) ?? '');

        return preg_match('/^\d{2}[A-Z0-9]{13}$/', $gstin) ? $gstin : null;
    }

    /**
     * Phones as their last ten digits, so "+91 40 2345 6789" matches "040-23456789".
     *
     * @param  list<string|null>  $phones
     * @return list<string>
     */
    private static function phones(array $phones): array
    {
        $out = [];
        foreach ($phones as $phone) {
            $mobile = MobileNumber::normalise($phone);
            $digits = $mobile !== null ? substr($mobile, 3) : substr(preg_replace('/\D+/', '', (string) $phone) ?? '', -10);
            if (strlen($digits) === 10) {
                $out[] = $digits;
            }
        }

        return array_values(array_unique($out));
    }
}
