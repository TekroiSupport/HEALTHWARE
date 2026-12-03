<?php

namespace App\Messaging;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Business Platform (Cloud API) [decision D14]: sends a template message from HWPL's
 * business number. Delivery statuses come back to /webhooks/whatsapp.
 */
class CloudWhatsAppSender implements WhatsAppSender
{
    public function __construct(
        private readonly string $url,
        private readonly string $version,
        private readonly string $phoneNumberId,
        private readonly string $token,
        private readonly int $timeout = 20,
    ) {}

    public function send(string $to, string $template, string $language, array $params): string
    {
        $body = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $language],
                'components' => $params === [] ? [] : [['type' => 'body', 'parameters' => array_map(fn (string $p) => ['type' => 'text', 'text' => $p], $params)]],
            ],
        ];

        try {
            $response = Http::withToken($this->token)->acceptJson()->timeout($this->timeout)
                ->post(rtrim($this->url, '/')."/{$this->version}/{$this->phoneNumberId}/messages", $body);
        } catch (ConnectionException $e) {
            throw new MessageFailed('WhatsApp could not be reached: '.$e->getMessage());
        }

        if ($response->successful() && is_string($id = $response->json('messages.0.id'))) {
            return $id;
        }
        $error = trim(($response->json('error.message') ?? 'HTTP '.$response->status()).' '.($response->json('error.error_data.details') ?? ''));

        // 4xx is the request itself (number, template, parameters): sending again will not help
        throw new MessageFailed('WhatsApp refused the message: '.mb_substr($error, 0, 250), $response->clientError() && $response->status() !== 429);
    }
}
