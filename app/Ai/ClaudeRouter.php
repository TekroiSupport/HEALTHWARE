<?php

namespace App\Ai;

use App\Domain\Ask\AskIntents;

/**
 * Claude picks which set question a free question means [D28]. Only the question is sent.
 */
class ClaudeRouter implements AskRouter
{
    public function __construct(private readonly ClaudeJson $claude) {}

    public function route(string $question): ?string
    {
        $choices = implode("\n", array_map(fn ($k, $v) => "{$k}: {$v[0]} (e.g. \"{$v[1]}\")", array_keys(AskIntents::ALL), AskIntents::ALL));
        $data = $this->claude->ask(
            "A sales executive of Healthware, a medical equipment distributor in India, typed a question into their CRM. Choose which of these questions it asks, or \"none\" if it asks none of them:\n{$choices}",
            mb_substr($question, 0, 300),
            [
                'type' => 'object',
                'properties' => ['intent' => ['type' => 'string', 'enum' => [...array_keys(AskIntents::ALL), 'none']]],
                'required' => ['intent'],
                'additionalProperties' => false,
            ],
            'question routing',
        );
        $intent = $data['intent'] ?? null;

        return AskIntents::valid(is_string($intent) ? $intent : null) ? $intent : null;
    }
}
