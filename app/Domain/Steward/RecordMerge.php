<?php

namespace App\Domain\Steward;

use App\Domain\Accounts\DuplicateCheck;
use App\Domain\Identity\MobileNumber;

/**
 * The steward queue (the accepted prototype's "Steward queue"; docs/SPEC.md section 23.5): possible
 * duplicate hospitals and doctors, and merging two into one while keeping every linked record.
 *
 * Pure: the caller passes the rows.
 */
final class RecordMerge
{
    public const KINDS = ['account' => 'Hospital', 'doctor' => 'Doctor'];

    /** Hospitals sharing a city and first name word beyond this many are not compared by name. */
    private const MAX_GROUP = 400;

    /**
     * Every table and column pointing at an account or a doctor. A test compares this with the
     * database's foreign keys, so a new table cannot be forgotten.
     */
    public const REFERENCES = [
        'account' => [
            'account_departments.account_id', 'account_doctor.account_id', 'account_fit_scores.account_id', 'account_installs.account_id',
            'account_procedures.account_id', 'account_summaries.account_id', 'activities.account_id', 'cae_trainings.account_id',
            'customer_requests.account_id', 'demos.account_id', 'end_user_pos.account_id', 'leads.account_id', 'opportunities.account_id',
            'order_requests.account_id', 'pcpndt_clearances.account_id', 'pcpndt_documents.account_id', 'tenders.account_id',
            'toumai_programmes.account_id',
            // no foreign key: monthly snapshots, moved so reports keep one hospital
            'forecast_snapshots.account_id',
        ],
        'doctor' => [
            'account_doctor.doctor_id', 'activities.doctor_id', 'doctor_consents.doctor_id', 'follow_up_drafts.doctor_id',
            'library_shares.doctor_id', 'opportunities.doctor_id',
        ],
    ];

    /**
     * Tables where the merged record's rows may collide with the kept one's: the other columns of
     * the unique key. A colliding row of the merged record is dropped; the kept record's stays.
     * An empty list: one row per record.
     */
    public const UNIQUE = [
        'account' => [
            'account_departments' => ['specialty'], 'account_doctor' => ['doctor_id'], 'account_fit_scores' => ['principal_id'],
            'account_procedures' => ['procedure'], 'account_summaries' => ['user_id'], 'pcpndt_clearances' => [],
        ],
        'doctor' => ['account_doctor' => ['account_id']],
    ];

    /** Fields the kept record takes from the merged one when its own is empty. */
    public const FILL = [
        'account' => ['tag', 'area', 'state', 'pin', 'owner_id', 'phone', 'email', 'website', 'gstin', 'pan', 'beds', 'ots', 'sap_card_code', 'verified_at', 'verified_by'],
        'doctor' => ['focus', 'kol_level', 'mobile', 'email'],
    ];

    /**
     * Why these two may not be merged.
     *
     * @param  array<string, mixed>  $kept
     * @param  array<string, mixed>  $merged
     */
    public static function problem(string $kind, array $kept, array $merged): ?string
    {
        if ($kept['id'] === $merged['id']) {
            return 'Choose two different records.';
        }
        if ($kept['company'] !== $merged['company']) {
            return 'They belong to different companies.';
        }
        if ($kind === 'account' && filled($kept['sap_card_code'] ?? null) && filled($merged['sap_card_code'] ?? null) && $kept['sap_card_code'] !== $merged['sap_card_code']) {
            return "Both are customers in SAP ({$kept['sap_card_code']} and {$merged['sap_card_code']}). Merge them in SAP first, then here.";
        }

        return null;
    }

    /**
     * What the kept record takes from the merged one: its empty fields, filled. Remarks are joined.
     *
     * @param  array<string, mixed>  $kept
     * @param  array<string, mixed>  $merged
     * @return array<string, mixed>
     */
    public static function fill(string $kind, array $kept, array $merged): array
    {
        $out = [];
        foreach (self::FILL[$kind] as $f) {
            if (blank($kept[$f] ?? null) && filled($merged[$f] ?? null)) {
                $out[$f] = $merged[$f];
            }
        }
        $remarks = trim((string) ($merged['remarks'] ?? ''));
        if ($remarks !== '' && ! str_contains((string) ($kept['remarks'] ?? ''), $remarks)) {
            $out['remarks'] = trim(($kept['remarks'] ? $kept['remarks']."\n" : '')."From {$merged['name']}: {$remarks}");
        }

        return $out;
    }

    /**
     * Possible duplicate hospitals: GSTIN, phone, or the same or a similar name in one city.
     *
     * @param  list<array{id: int, name: string, city: string, gstin: ?string, phones: list<?string>}>  $rows
     * @param  array<string, true>  $dismissed  "low:high" pairs marked different
     * @return list<array{a: int, b: int, reasons: list<string>}>
     */
    public static function accountPairs(array $rows, array $dismissed = []): array
    {
        // each row normalised once
        $norm = array_map(fn ($r) => [
            'id' => $r['id'], 'name' => DuplicateCheck::name($r['name']),
            'city' => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($r['city'])) ?? ''),
            'gstin' => DuplicateCheck::gstin($r['gstin'] ?? null),
            'phones' => array_values(array_unique(array_filter(array_map(fn ($p) => ($d = substr(preg_replace('/\D/', '', (string) $p), -10)) && strlen($d) === 10 ? $d : null, $r['phones'] ?? [])))),
        ], $rows);
        // only rows that can match are compared: the same GSTIN, the same phone, or the same city
        // and the same first word of the name (thousands of accounts, not millions of comparisons)
        $groups = [];
        foreach ($norm as $i => $r) {
            if ($r['gstin'] !== null) {
                $groups["g:{$r['gstin']}"][] = $i;
            }
            foreach ($r['phones'] as $digits) {
                $groups["p:{$digits}"][] = $i;
            }
            $groups['n:'.$r['city'].'|'.explode(' ', $r['name'])[0]][] = $i;
        }
        $pairs = [];
        $seen = [];
        foreach ($groups as $group => $members) {
            $members = array_values(array_unique($members));
            $n = count($members);
            // a very common first word in one city ("sri", "st"): too many to compare by name
            if ($n > self::MAX_GROUP && str_starts_with((string) $group, 'n:')) {
                continue;
            }
            for ($x = 0; $x < $n; $x++) {
                for ($y = $x + 1; $y < $n; $y++) {
                    $key = $members[$x].':'.$members[$y];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    [$a, $b] = [$norm[$members[$x]], $norm[$members[$y]]];
                    // the same reasons, in the same order, as DuplicateCheck::matches
                    $reasons = [];
                    if ($a['gstin'] !== null && $a['gstin'] === $b['gstin']) {
                        $reasons[] = 'Same GSTIN';
                    }
                    if ($a['phones'] !== [] && array_intersect($a['phones'], $b['phones']) !== []) {
                        $reasons[] = 'Same phone number';
                    }
                    if ($a['city'] !== '' && $a['city'] === $b['city']) {
                        $sim = DuplicateCheck::similarity($a['name'], $b['name']);
                        if ($sim >= 1.0) {
                            $reasons[] = 'Same name in the same city';
                        } elseif ($sim >= DuplicateCheck::SIMILAR) {
                            $reasons[] = 'Similar name in the same city';
                        }
                    }
                    if ($reasons !== []) {
                        self::add($pairs, $a['id'], $b['id'], $reasons, $dismissed);
                    }
                }
            }
        }

        return self::sorted($pairs);
    }

    /**
     * Possible duplicate doctors: the same mobile or email, or the same or a similar name at a
     * hospital they share.
     *
     * @param  list<array{id: int, name: string, mobile: ?string, email: ?string, accounts: list<int>}>  $rows
     * @param  array<string, true>  $dismissed
     * @return list<array{a: int, b: int, reasons: list<string>}>
     */
    public static function doctorPairs(array $rows, array $dismissed = []): array
    {
        $pairs = [];
        $norm = array_map(fn ($r) => [
            'id' => $r['id'], 'name' => self::doctorName($r['name']), 'mobile' => MobileNumber::normalise($r['mobile']),
            'email' => filled($r['email']) ? mb_strtolower(trim($r['email'])) : null, 'accounts' => $r['accounts'],
        ], $rows);
        // only doctors that can match are compared: the same mobile, email or hospital
        $groups = [];
        foreach ($norm as $i => $d) {
            if ($d['mobile'] !== null) {
                $groups["m:{$d['mobile']}"][] = $i;
            }
            if ($d['email'] !== null) {
                $groups["e:{$d['email']}"][] = $i;
            }
            foreach ($d['accounts'] as $acc) {
                $groups["a:{$acc}"][] = $i;
            }
        }
        $seen = [];
        foreach ($groups as $members) {
            $members = array_values(array_unique($members));
            $n = count($members);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $key = $members[$i].':'.$members[$j];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    [$x, $y] = [$norm[$members[$i]], $norm[$members[$j]]];
                    $reasons = [];
                    if ($x['mobile'] !== null && $x['mobile'] === $y['mobile']) {
                        $reasons[] = 'Same mobile';
                    }
                    if ($x['email'] !== null && $x['email'] === $y['email']) {
                        $reasons[] = 'Same email';
                    }
                    if (array_intersect($x['accounts'], $y['accounts']) !== []) {
                        $sim = DuplicateCheck::similarity($x['name'], $y['name']);
                        if ($sim >= 1.0 || self::initialsMatch($x['name'], $y['name'])) {
                            $reasons[] = 'Same name at the same hospital';
                        } elseif ($sim >= DuplicateCheck::SIMILAR) {
                            $reasons[] = 'Similar name at the same hospital';
                        }
                    }
                    if ($reasons !== []) {
                        self::add($pairs, $x['id'], $y['id'], $reasons, $dismissed);
                    }
                }
            }
        }

        return self::sorted($pairs);
    }

    public static function pairKey(int $a, int $b): string
    {
        return min($a, $b).':'.max($a, $b);
    }

    /**
     * "Dr. K. Ramesh Kumar" → "k ramesh kumar".
     */
    public static function doctorName(string $name): string
    {
        $n = mb_strtolower($name);
        $n = preg_replace('/[^\p{L}\s]+/u', ' ', $n) ?? '';
        $words = array_filter(explode(' ', $n), fn ($w) => $w !== '' && ! in_array($w, ['dr', 'doctor', 'prof', 'mr', 'mrs', 'ms'], true));

        return implode(' ', $words);
    }

    /**
     * "ramesh kumar" and "k ramesh": every full word of the shorter appears in the longer, and its
     * initials stand for the rest.
     */
    private static function initialsMatch(string $a, string $b): bool
    {
        $wa = explode(' ', $a);
        $wb = explode(' ', $b);
        if (count($wa) < 2 && count($wb) < 2) {
            return false;
        }
        $full = fn ($ws) => array_values(array_filter($ws, fn ($w) => mb_strlen($w) > 1));
        $initials = fn ($ws) => array_values(array_filter($ws, fn ($w) => mb_strlen($w) === 1));
        $shared = array_intersect($full($wa), $full($wb));
        if ($shared === []) {
            return false;
        }
        foreach ([[$wa, $wb], [$wb, $wa]] as [$p, $q]) {
            foreach ($initials($p) as $i) {
                $fits = array_filter(array_diff($full($q), $shared), fn ($w) => str_starts_with($w, $i));
                if ($fits === []) {
                    return false;
                }
            }
        }

        return $initials($wa) !== [] || $initials($wb) !== [];
    }

    /**
     * @param  array<string, array{a: int, b: int, reasons: list<string>}>  $pairs
     * @param  array<string, true>  $dismissed
     * @param  list<string>  $reasons
     */
    private static function add(array &$pairs, int $a, int $b, array $reasons, array $dismissed): void
    {
        $key = self::pairKey($a, $b);
        if (! isset($dismissed[$key])) {
            $pairs[$key] = ['a' => min($a, $b), 'b' => max($a, $b), 'reasons' => array_values(array_unique([...($pairs[$key]['reasons'] ?? []), ...$reasons]))];
        }
    }

    /**
     * @param  array<string, array{a: int, b: int, reasons: list<string>}>  $pairs
     * @return list<array{a: int, b: int, reasons: list<string>}>
     */
    private static function sorted(array $pairs): array
    {
        $out = array_values($pairs);
        usort($out, fn ($x, $y) => [count($y['reasons']), $x['a'], $x['b']] <=> [count($x['reasons']), $y['a'], $y['b']]);

        return $out;
    }
}
