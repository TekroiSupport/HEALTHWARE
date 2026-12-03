<?php

namespace App\Ai;

/**
 * No AI connected (AI_DRIVER=none, the default): every draft is the standard one.
 */
class NoAiWriter implements FollowUpWriter
{
    public function write(string $kind, array $facts): ?array
    {
        return null;
    }

    public function isAi(): bool
    {
        return false;
    }
}
