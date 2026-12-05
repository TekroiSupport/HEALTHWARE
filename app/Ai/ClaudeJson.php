<?php

namespace App\Ai;

use Anthropic\Beta\Messages\BetaJSONOutputFormat;
use Anthropic\Beta\Messages\BetaOutputConfig;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Illuminate\Support\Facades\Log;

/**
 * One request to Claude for a JSON answer of a fixed shape (docs/SPEC.md section 17). Any error,
 * refusal or unreadable answer gives null, and the caller falls back to its standard text.
 */
class ClaudeJson
{
    public function __construct(private readonly Client $client, private readonly string $model) {}

    /**
     * @param  array<string, mixed>  $schema  a JSON schema object with additionalProperties false
     * @return array<string, mixed>|null
     */
    public function ask(string $system, string $prompt, array $schema, string $purpose): ?array
    {
        try {
            $response = $this->client->beta->messages->create(
                maxTokens: 4000,
                model: $this->model,
                system: $system,
                messages: [['role' => 'user', 'content' => $prompt]],
                outputConfig: BetaOutputConfig::with(effort: 'low', format: BetaJSONOutputFormat::with(schema: $schema)),
                // on a policy decline the API retries on its default fallback model
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIException $e) {
            Log::warning("AI {$purpose} failed: ".$e->getMessage());

            return null;
        }
        if ($response->stopReason !== 'end_turn') {
            return null;
        }
        foreach ($response->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                return is_array($data) ? $data : null;
            }
        }

        return null;
    }
}
