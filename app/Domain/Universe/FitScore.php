<?php

namespace App\Domain\Universe;

/**
 * How well a hospital fits a principal (docs/SPEC.md section 23.2; prototype "Fit rule"):
 * the sum of the weights of the factors it earns, at most 100, with every factor listed as a
 * reason, earned or not. Prospect from 60, watch list from 40 (Admin sets both).
 *
 * A rule is a list of factors, each {kind, label, weight, params}:
 * - DEPARTMENT     a department in one of params.specialties
 * - PROCEDURES     params.procedures add up to at least params.min a month
 * - OTS            at least params.min operating theatres
 * - BEDS           at least params.min beds
 * - KOL            a KOL among the hospital's doctors
 * - NO_INSTALL     nothing of params.category installed, by anyone
 * - NO_COMPETITOR  no competitor's params.category installed
 *
 * Pure.
 */
final class FitScore
{
    public const KINDS = ['DEPARTMENT', 'PROCEDURES', 'OTS', 'BEDS', 'KOL', 'NO_INSTALL', 'NO_COMPETITOR'];

    public const PROSPECT = 'Prospect';

    public const WATCH = 'Watch list';

    public const LOW = 'Low fit';

    /**
     * @param  list<array{kind: string, label: string, weight: int, params?: array<string, mixed>}>  $factors
     * @param  array{specialties: list<string>, procedures: array<string, int>, ots: int|null, beds: int|null, kol: bool, installs: list<array{category: string, competitor: bool}>}  $facts
     * @return array{score: int, reasons: list<array{label: string, weight: int, earned: bool}>}
     */
    public static function score(array $factors, array $facts): array
    {
        $score = 0;
        $reasons = [];
        foreach ($factors as $f) {
            $earned = self::earns($f, $facts);
            $score += $earned ? (int) $f['weight'] : 0;
            $reasons[] = ['label' => $f['label'], 'weight' => (int) $f['weight'], 'earned' => $earned];
        }

        return ['score' => min(100, $score), 'reasons' => $reasons];
    }

    public static function band(int $score, int $prospectAt, int $watchAt): string
    {
        return $score >= $prospectAt ? self::PROSPECT : ($score >= $watchAt ? self::WATCH : self::LOW);
    }

    /**
     * What is wrong with a rule before Admin saves it.
     *
     * @param  list<array<string, mixed>>  $factors
     * @return list<string>
     */
    public static function ruleProblems(array $factors, int $prospectAt, int $watchAt): array
    {
        $out = [];
        if ($factors === []) {
            $out[] = 'Add at least one factor.';
        }
        $total = 0;
        foreach ($factors as $n => $f) {
            $at = 'Factor '.($n + 1);
            $kind = $f['kind'] ?? '';
            $p = $f['params'] ?? [];
            if (! in_array($kind, self::KINDS, true)) {
                $out[] = "{$at}: choose what it checks.";

                continue;
            }
            if (trim((string) ($f['label'] ?? '')) === '') {
                $out[] = "{$at}: give it a label.";
            }
            $w = $f['weight'] ?? null;
            if (! is_int($w) || $w < 1 || $w > 100) {
                $out[] = "{$at}: the weight is a whole number from 1 to 100.";
            } else {
                $total += $w;
            }
            $problem = match ($kind) {
                'DEPARTMENT' => empty($p['specialties']) ? 'choose the specialties.' : null,
                'PROCEDURES' => empty($p['procedures']) ? 'choose the procedures.' : (! is_int($p['min'] ?? null) || $p['min'] < 1 ? 'give the monthly minimum.' : null),
                'OTS', 'BEDS' => ! is_int($p['min'] ?? null) || $p['min'] < 1 ? 'give the minimum.' : null,
                'NO_INSTALL', 'NO_COMPETITOR' => empty($p['category']) ? 'choose the equipment.' : null,
                default => null,
            };
            if ($problem !== null) {
                $out[] = "{$at}: {$problem}";
            }
        }
        if ($total > 100) {
            $out[] = "The weights add up to {$total}; the most is 100.";
        }
        if ($watchAt < 1 || $prospectAt > 100 || $watchAt >= $prospectAt) {
            $out[] = 'The watch list starts below the prospect mark, and both are from 1 to 100.';
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $facts
     */
    private static function earns(array $f, array $facts): bool
    {
        $p = $f['params'] ?? [];

        return match ($f['kind']) {
            'DEPARTMENT' => array_intersect($facts['specialties'], $p['specialties'] ?? []) !== [],
            'PROCEDURES' => array_sum(array_intersect_key($facts['procedures'], array_flip($p['procedures'] ?? []))) >= (int) ($p['min'] ?? PHP_INT_MAX),
            'OTS' => $facts['ots'] !== null && $facts['ots'] >= (int) $p['min'],
            'BEDS' => $facts['beds'] !== null && $facts['beds'] >= (int) $p['min'],
            'KOL' => $facts['kol'],
            'NO_INSTALL' => ! self::has($facts['installs'], $p['category'] ?? '', false),
            'NO_COMPETITOR' => ! self::has($facts['installs'], $p['category'] ?? '', true),
            default => false,
        };
    }

    /**
     * @param  list<array{category: string, competitor: bool}>  $installs
     */
    private static function has(array $installs, string $category, bool $competitorOnly): bool
    {
        foreach ($installs as $i) {
            if ($i['category'] === $category && (! $competitorOnly || $i['competitor'])) {
                return true;
            }
        }

        return false;
    }
}
