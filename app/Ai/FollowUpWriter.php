<?php

namespace App\Ai;

/**
 * Writes the text of a follow-up draft from its facts (docs/SPEC.md sections 14 and 17). A draft
 * only: a person reviews, edits and decides. Returns null when it has nothing usable, and the
 * standard draft is used instead.
 */
interface FollowUpWriter
{
    /**
     * @param  array<string, string>  $facts
     * @return array{subject: mixed, message: mixed}|null
     */
    public function write(string $kind, array $facts): ?array;

    /** Shown on the draft: "AI draft" or "Standard draft". */
    public function isAi(): bool;
}
