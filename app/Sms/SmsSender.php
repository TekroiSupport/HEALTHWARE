<?php

namespace App\Sms;

/**
 * Sends one SMS. The provider is chosen with SMS_DRIVER (config/services.php).
 *
 * Indian providers need the sender ID and every message template registered on
 * DLT (TRAI rules) before they deliver; the text passed here must match the
 * registered template exactly.
 */
interface SmsSender
{
    /**
     * @param  string  $mobile  +91 and ten digits
     *
     * @throws SmsFailed when the provider refuses or cannot be reached
     */
    public function send(string $mobile, string $message): void;
}
