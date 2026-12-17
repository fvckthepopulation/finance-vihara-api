<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    // KM API (aplikasi KalyanaMitta) — kabar settlement sudah direkon
    // (POST {url}/api/v1/vihara-finance/donations/reconciled) dan pembatalannya
    // (POST {url}/api/v1/vihara-finance/donations/unreconciled). token = env
    // VIHARA_FINANCE_INBOUND_TOKEN di KM API. Saklar default mati.
    'km_api' => [
        'url' => env('KM_API_URL', ''),
        'token' => env('KM_API_TOKEN', ''),
        'timeout' => (int) env('KM_API_TIMEOUT', 10),
        'recon_feedback_enabled' => filter_var(env('KM_RECON_FEEDBACK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // KM Finance (KalyanaMitta) — shared secret webhook M2M.
    'km' => [
        'webhook_token' => env('KM_WEBHOOK_TOKEN'),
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

];
