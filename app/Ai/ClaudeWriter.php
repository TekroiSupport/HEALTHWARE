<?php

namespace App\Ai;

use Anthropic\Beta\Messages\BetaJSONOutputFormat;
use Anthropic\Beta\Messages\BetaOutputConfig;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Illuminate\Support\Facades\Log;

/**
 * Follow-up drafts written by Claude (AI_DRIVER=anthropic). Only the draft's facts are sent:
 * what the Exec may see anyway, never MSP, cost or margin (section 17). Any failure or refusal
 * gives null, and the standard draft is used.
 */
class ClaudeWriter implements FollowUpWriter
{
    private const SYSTEM = <<<'TXT'
        You draft follow-up messages for sales executives of Healthware, a distributor of medical equipment in India, writing to doctors and hospital staff.
        Write in the executive's voice: courteous, brief and specific to the facts given. Indian English. No emojis, no exaggeration, no promises of price, discount, delivery or availability that the facts do not state.
        Use only the facts provided. If a fact is missing, leave it out rather than invent it. Never mention internal notes, approvals, margins or other customers.
        For a WhatsApp message: at most 4 short sentences, no subject line needed (give a short subject anyway for the record).
        For an email: a subject and a short body with greeting and sign-off.
        For a call reminder or meeting request: the subject is the action to take, the message is 2 to 4 short talking points for the executive, not addressed to the customer.
        Sign off with the executive's name and "Healthware" where a sign-off is used.
        TXT;

    public function __construct(private readonly Client $client, private readonly string $model) {}

    public function write(string $kind, array $facts): ?array
    {
        $lines = implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($facts), $facts));
        try {
            $response = $this->client->beta->messages->create(
                maxTokens: 4000,
                model: $this->model,
                system: self::SYSTEM,
                messages: [['role' => 'user', 'content' => "Draft this follow-up.\n\n{$lines}"]],
                outputConfig: BetaOutputConfig::with(
                    effort: 'low',
                    format: BetaJSONOutputFormat::with(schema: [
                        'type' => 'object',
                        'properties' => ['subject' => ['type' => 'string'], 'message' => ['type' => 'string']],
                        'required' => ['subject', 'message'],
                        'additionalProperties' => false,
                    ]),
                ),
                // on a policy decline the API retries on its default fallback model
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIException $e) {
            Log::warning('AI follow-up draft failed: '.$e->getMessage());

            return null;
        }
        if ($response->stopReason !== 'end_turn') {
            return null;
        }
        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                return is_array($data) ? ['subject' => $data['subject'] ?? null, 'message' => $data['message'] ?? null] : null;
            }
        }

        return null;
    }

    public function isAi(): bool
    {
        return true;
    }
}
