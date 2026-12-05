<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * SAP Service Layer, used only by the queue worker (docs/SPEC.md sections 2 and 6).
     * SAP_SL_VERIFY: true, false, or the path of the CA certificate SAP's server uses.
     */
    'sap_sl' => [
        'url' => env('SAP_SL_URL'),
        'company' => env('SAP_SL_COMPANY'),
        'username' => env('SAP_SL_USERNAME'),
        'password' => env('SAP_SL_PASSWORD'),
        'pool_size' => (int) env('SAP_SL_POOL_SIZE', 4),
        'timeout' => (int) env('SAP_SL_TIMEOUT', 60),
        'verify' => match (env('SAP_SL_VERIFY', true)) {
            'false', false => false,
            'true', true, null, '' => true,
            default => env('SAP_SL_VERIFY'),
        },
    ],

    /*
     * SMS for sign-in codes (docs/SPEC.md section 3.4). Only "log" exists until
     * Healthware chooses a provider; add its sender class and a driver name here.
     */
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'sender_id' => env('SMS_SENDER_ID', 'HWPLCR'),
        'otp_template_id' => env('SMS_OTP_TEMPLATE_ID'),
        // the log driver refuses in production unless this is set, for a trial on the real server before any real user
        'log_in_production' => (bool) env('SMS_LOG_IN_PRODUCTION', false),
    ],

    /*
     * WhatsApp Business [decision D14] (docs/SPEC.md section 17). "log" writes messages to the
     * server log; "cloud" sends through the WhatsApp Business Platform (Cloud API).
     */
    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'log'),
        'url' => env('WHATSAPP_API_URL', 'https://graph.facebook.com'),
        'version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    ],

    /*
     * AI drafts (docs/SPEC.md section 17): "none" uses the standard drafts; "anthropic" has Claude
     * write them. Drafts only: a person reviews and decides. Turn on only once HWPL agrees that
     * the facts of a follow-up (customer name, hospital, stage, quotation) go to the AI provider.
     */
    'ai' => [
        'driver' => env('AI_DRIVER', 'none'),
        'model' => env('AI_MODEL', 'claude-opus-5-5'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'timeout' => (float) env('AI_TIMEOUT', 60),
    ],

];
