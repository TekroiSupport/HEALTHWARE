<?php

namespace App\Messaging;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Writes WhatsApp messages to the server log instead of sending them: the default until HWPL's
 * WhatsApp Business account is connected [decision D14]. Not for production.
 */
class LogWhatsAppSender implements WhatsAppSender
{
    public function send(string $to, string $template, string $language, array $params): string
    {
        $ref = 'log-'.Str::uuid();
        Log::info("WhatsApp (not sent, WHATSAPP_DRIVER=log) to {$to}: {$template} [{$language}]", ['params' => $params, 'ref' => $ref]);

        return $ref;
    }
}
