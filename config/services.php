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

    /*
    |--------------------------------------------------------------------------
    | Bulgarian commercial register
    |--------------------------------------------------------------------------
    |
    | The registry agency's portal serves a company's published record as JSON
    | with no key and no published contract. It is used to fill in a new
    | company's details from its identifier, so a slow answer must never hold
    | the form up for long.
    |
    */

    'commercial_register' => [
        'url' => env('COMMERCIAL_REGISTER_URL', 'https://portal.registryagency.bg/CR/api/Deeds'),
        'timeout' => (int) env('COMMERCIAL_REGISTER_TIMEOUT', 8),
    ],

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

];
