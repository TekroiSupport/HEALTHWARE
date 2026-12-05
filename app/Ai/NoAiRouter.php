<?php

namespace App\Ai;

/**
 * No AI connected: only the word patterns of AskIntents recognise a question.
 */
class NoAiRouter implements AskRouter
{
    public function route(string $question): ?string
    {
        return null;
    }
}
