<?php

namespace App\Domain\Posting;

/**
 * A queued payload can refer to the SAP key of the job it depends on, which is
 * only known once that job has posted. For example a quotation for a new lead
 * waits for the lead's business partner:
 *
 *   ['CardCode' => '{{parent.CardCode}}', ...]
 *
 * Pure.
 */
final class ParentReference
{
    private const PATTERN = '/^\{\{parent\.([A-Za-z]+)\}\}$/';

    /**
     * Replace every placeholder with the parent's value. Unknown keys are left as
     * they are and listed, so the job fails with a clear message instead of
     * posting a placeholder to SAP.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, int|string>  $parent  e.g. ['DocEntry' => 812, 'CardCode' => 'L00042']
     * @return array{payload: array<string, mixed>, missing: list<string>}
     */
    public static function fill(array $payload, array $parent): array
    {
        $missing = [];

        array_walk_recursive($payload, function (&$value) use ($parent, &$missing) {
            if (is_string($value) && preg_match(self::PATTERN, $value, $m)) {
                if (array_key_exists($m[1], $parent)) {
                    $value = $parent[$m[1]];
                } else {
                    $missing[] = $m[1];
                }
            }
        });

        return ['payload' => $payload, 'missing' => array_values(array_unique($missing))];
    }
}
