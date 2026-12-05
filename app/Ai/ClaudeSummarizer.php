<?php

namespace App\Ai;

/**
 * The Account 360 summary written by Claude (AI_DRIVER=anthropic) from the facts the viewer may
 * see; never amounts, MSP, cost or margin [D28].
 */
class ClaudeSummarizer implements AccountSummarizer
{
    private const SYSTEM = <<<'TXT'
        You brief sales executives of Healthware, a distributor of medical equipment in India, before they call on a hospital.
        From the facts given, write a summary of 3 to 5 short sentences in plain Indian English: who the hospital is, where things stand with Healthware, and what is pending. Then suggest one concrete next step for the executive, or none if nothing is pending.
        Use only the facts provided. Do not invent names, numbers, dates or opinions. Do not mention prices or amounts. No emojis, no headings, no bullet points.
        TXT;

    public function __construct(private readonly ClaudeJson $claude) {}

    public function summarise(array $facts): ?array
    {
        $lines = implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($facts), $facts));
        $data = $this->claude->ask(self::SYSTEM, "Summarise this account.\n\n{$lines}", [
            'type' => 'object',
            'properties' => ['summary' => ['type' => 'string'], 'next_step' => ['type' => 'string']],
            'required' => ['summary', 'next_step'],
            'additionalProperties' => false,
        ], 'account summary');

        return $data === null ? null : ['summary' => $data['summary'] ?? null, 'nextStep' => $data['next_step'] ?? null];
    }

    public function isAi(): bool
    {
        return true;
    }
}
