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

    'resend' => [
        'key' => env('RESEND_API_KEY'),
        // Segredo do webhook, entregue pelo provedor com o prefixo `whsec_`.
        // Sem ele a rota recusa todo evento: falha fechado.
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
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
    |--------------------------------------------------------------------------
    | Laravel Passport - Proxy OAuth2
    |--------------------------------------------------------------------------
    |
    | O frontend nunca acessa /oauth/token diretamente.
    | O backend injeta as credenciais do client via este proxy.
    |
    */
    'passport' => [
        'proxy_client_id' => env('PASSPORT_PROXY_CLIENT_ID'),
        'proxy_client_secret' => env('PASSPORT_PROXY_CLIENT_SECRET'),
    ],

];
