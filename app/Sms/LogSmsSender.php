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
        // in production the code would sit in the log, where anyone who reads it can sign in
        if (app()->isProduction() && ! config('services.sms.log_in_production')) {
            throw new SmsFailed('Sign-in codes cannot be sent: no SMS provider is set up (SMS_DRIVER=log). Ask IT.');
        }
        Log::info('SMS not sent (SMS_DRIVER=log)', ['to' => $mobile, 'message' => $message]);
    }
}
