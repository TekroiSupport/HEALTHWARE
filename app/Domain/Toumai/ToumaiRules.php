<?php

namespace App\Domain\Toumai;

/**
 * The Toumai programme after a robotic sale (docs/SPEC.md section 23.5): steps R1 to R5, in
 * order, and the instruments' limited uses. Pure.
 */
final class ToumaiRules
{
    public const STEPS = [
        'R1' => 'Site survey',
        'R2' => 'Case scheduling',
        'R3' => 'Surgeon training',
        'R4' => 'Theatre-team training',
        'R5' => 'Go-live',
    ];

    /** The step after R5: the site is live. */
    public const LIVE = 'LIVE';

    /** Uses left at which an instrument is shown as near the end of its life (prototype: 10). */
    public const NEAR_END = 10;

    /**
     * The step that follows, or LIVE after R5.
     */
    public static function next(string $step): string
    {
        $codes = array_keys(self::STEPS);
        $i = array_search($step, $codes, true);

        return $i === false || $i === count($codes) - 1 ? self::LIVE : $codes[$i + 1];
    }

    /**
     * What is missing to complete the current step.
     *
     * @param  array{survey: array<string, string>, surveyItems: list<string>, firstCaseOn: string|null, surgeonsTrained: int, theatreTrained: int, casesDone: int}  $f
     * @return list<string>
     */
    public static function missing(string $step, array $f): array
    {
        return match ($step) {
            'R1' => array_values(array_map(fn ($item) => "Survey: {$item} OK",
                array_filter($f['surveyItems'], fn ($item) => ($f['survey'][$item] ?? null) !== 'OK'))),
            'R2' => $f['firstCaseOn'] === null ? ['First case date scheduled'] : [],
            'R3' => $f['surgeonsTrained'] < 1 ? ['Number of surgeons trained'] : [],
            'R4' => $f['theatreTrained'] < 1 ? ['Number of theatre staff trained'] : [],
            'R5' => $f['casesDone'] < 1 ? ['First case done and logged'] : [],
            default => ['The site is live already.'],
        };
    }

    /**
     * An instrument's state from its life and uses.
     *
     * @return array{left: int, status: string, warn: bool, usable: bool}
     */
    public static function instrument(int $maxUses, int $used): array
    {
        $left = max(0, $maxUses - $used);

        return [
            'left' => $left,
            'status' => match (true) {
                $left === 0 => 'End of life',
                $left <= self::NEAR_END => "{$left} uses left",
                default => 'In use',
            },
            'warn' => $left <= self::NEAR_END,
            'usable' => $left > 0,
        ];
    }

    /**
     * Why a case cannot be logged, or null. A case needs the site past R2, and only
     * instruments of the site that still have uses.
     *
     * @param  list<array{name: string, usable: bool}>  $instruments
     */
    public static function caseProblem(string $step, string $doneOn, string $today, array $instruments): ?string
    {
        if (in_array($step, ['R1', 'R2'], true)) {
            return 'Cases are logged once the first case is scheduled and the survey is done (from R3).';
        }
        if ($doneOn > $today) {
            return 'A case is logged once it is done: the date cannot be in the future.';
        }
        foreach ($instruments as $i) {
            if (! $i['usable']) {
                return "{$i['name']} has reached the end of its life.";
            }
        }

        return null;
    }

    public static function label(string $step): string
    {
        return $step === self::LIVE ? 'Live' : $step.' '.(self::STEPS[$step] ?? $step);
    }
}
