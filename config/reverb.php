<?php

declare(strict_types=1);

return [

    'default' => 'reverb',

    /*
    |--------------------------------------------------------------------------
    | Servidor de WebSocket
    |--------------------------------------------------------------------------
    |
    | host e port são onde o processo escuta; hostname é o nome pelo qual a
    | aplicação o alcança para publicar. Um servidor só, sem escala horizontal.
    |
    */

    'servers' => [

        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => env('REVERB_SERVER_PORT', 8080),
            'path' => '',
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => 10_000,
            'scaling' => [
                'enabled' => false,
            ],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Aplicação aceita pelo servidor
    |--------------------------------------------------------------------------
    |
    | As mesmas credenciais da conexão reverb de config/broadcasting.php. A
    | conexão só é aceita com Origin no host do frontend (APP_FRONTEND_URL).
    |
    */

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => env('REVERB_PORT', 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                ],
                'allowed_origins' => [parse_url((string) env('APP_FRONTEND_URL', 'http://localhost:3000'), PHP_URL_HOST)],
                'ping_interval' => 60,
                'activity_timeout' => 30,
                'max_message_size' => 10_000,
                'accept_client_events_from' => 'members',
            ],
        ],

    ],

];
