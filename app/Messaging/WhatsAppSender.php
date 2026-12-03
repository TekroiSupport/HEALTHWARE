<?php

namespace App\Messaging;

/**
 * Sends an approved WhatsApp template message [decision D14]. Returns the provider's message id,
 * which its delivery callbacks refer to.
 */
interface WhatsAppSender
{
    /**
     * @param  string  $to  country code and number, digits only
     * @param  list<string>  $params  the template's body parameters, in order
     *
     * @throws MessageFailed
     */
    public function send(string $to, string $template, string $language, array $params): string;
}
