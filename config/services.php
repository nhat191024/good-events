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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'opencage' => [
        'key' => env('OPEN_CAGE_API_KEY'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'apple' => [
        'service_id' => env('APPLE_SERVICE_ID'),
        'ios_bundle_id' => env('APPLE_IOS_BUNDLE_ID'),
        'redirect' => env('APPLE_REDIRECT_URI'),
    ],

    'payos' => [
        'base_url' => env('PAYOS_BASE_URL', 'https://api-merchant.payos.vn'),
        'client_id' => env('PAYOS_CLIENT_ID', ''),
        'api_key' => env('PAYOS_API_KEY', ''),
        'checksum_key' => env('PAYOS_CHECKSUM_KEY', ''),
        'partner_code' => env('PAYOS_PARTNER_CODE', ''),
        'app_deep_link' => env('APP_PAYMENT_RESULT_DEEPLINK_URL', ''),
    ],

    'agora' => [
        'app_id' => env('AGORA_APP_ID'),
        'app_certificate' => env('AGORA_APP_CERTIFICATE'),
        'token_ttl' => (int) env('AGORA_TOKEN_TTL', 3600),
        'call_ttl' => (int) env('AGORA_CALL_TTL', 14400),
        'ring_ttl' => (int) env('AGORA_RING_TTL', 45),
        'ncs_secret' => env('AGORA_NCS_SECRET'),
    ],

    'apns_voip' => [
        'team_id' => env('APNS_TEAM_ID'),
        'key_id' => env('APNS_KEY_ID'),
        'bundle_id' => env('APNS_BUNDLE_ID', 'com.sukientot.app'),
        'private_key' => env('APNS_PRIVATE_KEY'),
        'environment' => env('APNS_ENVIRONMENT', 'development'),
    ],
];
