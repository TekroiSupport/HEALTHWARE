<?php

namespace App\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Writes the SMS to the application log instead of sending it. Used until
 * Healthware chooses an SMS provider, and in development and tests.
 * Never use it in production: anyone who can read the log can sign in.
 */
class LogSmsSender implements SmsSender
{
    public function send(string $mobile, string $message): void
    {
        Log::info('SMS not sent (SMS_DRIVER=log)', ['to' => $mobile, 'message' => $message]);
    }
}
