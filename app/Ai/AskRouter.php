<?php

namespace App\Ai;

/**
 * Picks which of Ask TEKAI's set questions a free question means (docs/SPEC.md section 17). It
 * sees only the question, never the person's data. Null: none of them.
 */
interface AskRouter
{
    public function route(string $question): ?string;
}
