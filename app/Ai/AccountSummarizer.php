<?php

namespace App\Ai;

/**
 * Writes the Account 360 summary from its facts (docs/SPEC.md section 17). Null: use the standard
 * summary.
 */
interface AccountSummarizer
{
    /**
     * @param  array<string, string>  $facts
     * @return array{summary: mixed, nextStep: mixed}|null
     */
    public function summarise(array $facts): ?array;

    public function isAi(): bool;
}
