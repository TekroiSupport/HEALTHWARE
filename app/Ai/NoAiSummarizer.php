<?php

namespace App\Ai;

/**
 * No AI connected (AI_DRIVER=none): the standard summary.
 */
class NoAiSummarizer implements AccountSummarizer
{
    public function summarise(array $facts): ?array
    {
        return null;
    }

    public function isAi(): bool
    {
        return false;
    }
}
