<?php

namespace App\Domain\Demos;

/**
 * The engineer's report and the customer feedback form, both needed to close a demo
 * (docs/SPEC.md section 11.2, step 6; questions are decision D11).
 *
 * Pure.
 */
final class DemoFeedback
{
    public const MIN = 1;

    public const MAX = 5;

    /**
     * @param  list<string>  $questions  codes of the active questions
     * @param  array<string, mixed>  $in  report, given_by, scores: code => 1..5
     * @return array<string, string>
     */
    public static function problems(array $questions, array $in): array
    {
        $out = [];
        if (trim((string) ($in['report'] ?? '')) === '') {
            $out['report'] = "Write the engineer's report.";
        }
        if (trim((string) ($in['given_by'] ?? '')) === '') {
            $out['given_by'] = 'Say who gave the feedback.';
        }
        $scores = (array) ($in['scores'] ?? []);
        $unscored = array_filter($questions, function ($q) use ($scores) {
            $v = $scores[$q] ?? null;

            return ! is_numeric($v) || (int) $v != $v || $v < self::MIN || $v > self::MAX;
        });
        if ($unscored !== []) {
            $out['scores'] = 'Rate every question from 1 to 5 ('.count($unscored).' missing).';
        }

        return $out;
    }

    /**
     * Average of the scores, one decimal.
     *
     * @param  array<string, int>  $scores
     */
    public static function average(array $scores): ?float
    {
        return $scores === [] ? null : round(array_sum($scores) / count($scores), 1);
    }
}
