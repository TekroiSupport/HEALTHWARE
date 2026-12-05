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
        // in production a message "sent" to the log would be marked sent and never arrive
        if (app()->isProduction()) {
            throw new MessageFailed('Not sent: WhatsApp is not connected yet (WHATSAPP_DRIVER=log).', permanent: true);
        }
        $ref = 'log-'.Str::uuid();
        Log::info("WhatsApp (not sent, WHATSAPP_DRIVER=log) to {$to}: {$template} [{$language}]", ['params' => $params, 'ref' => $ref]);

        return $ref;
    }
}
