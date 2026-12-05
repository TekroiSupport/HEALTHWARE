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
        $pairs = [];
        $count = count($rows);
        for ($i = 0; $i < $count; $i++) {
            $others = array_slice($rows, $i + 1);
            foreach (DuplicateCheck::matches($rows[$i], $others) as $m) {
                self::add($pairs, $rows[$i]['id'], (int) $m['id'], $m['reasons'], $dismissed);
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
        $count = count($norm);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                [$x, $y] = [$norm[$i], $norm[$j]];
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
        usort($out, fn ($x, $y) => [count($y['reasons']), $x['a']] <=> [count($x['reasons']), $y['a']]);

        return $out;
    }
}
