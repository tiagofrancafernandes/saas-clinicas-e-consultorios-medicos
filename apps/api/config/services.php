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

    'evolution_api' => [
        'base_url' => env('EVOLUTION_API_GLOBAL_BASE_URL', env('EVOLUTION_API_BASE_URL', 'https://evolution-api.tiagofranca.com')),

        'global' => [
            'enabled' => (bool) env('EVOLUTION_API_GLOBAL_ENABLED', true),
            'base_url' => env('EVOLUTION_API_GLOBAL_BASE_URL', env('EVOLUTION_API_BASE_URL', 'https://evolution-api.tiagofranca.com')),
            'instance_name' => env('EVOLUTION_API_GLOBAL_INSTANCE_NAME'),
            'api_key' => env('EVOLUTION_API_GLOBAL_APIKEY', env('EVOLUTION_API_GLOBAL_KEY')),
            'timeout' => (int) (env('EVOLUTION_API_GLOBAL_TIMEOUT', env('EVOLUTION_API_TIMEOUT')) ?: 20),
        ],

        'timeout' => (int) (env('EVOLUTION_API_GLOBAL_TIMEOUT', env('EVOLUTION_API_TIMEOUT')) ?: 20),

        /**
         * For when you want to force a recipient (Useful for example for testing or local environment, demonstration or others)
         */
        'forced_recipient_enabled' => filter_var(env('EVOLUTION_API_FORCED_RECIPIENT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'forced_recipient' => preg_replace('/\D+/', '', (string) env('EVOLUTION_API_FORCED_RECIPIENT', '')) ?: null,
    ],
];
