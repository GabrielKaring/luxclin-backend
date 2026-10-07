<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS)
    |--------------------------------------------------------------------------
    |
    | Só as origens de CORS_ALLOWED_ORIGINS (lista por vírgula) chamam a API
    | pelo navegador. '*' é descartado: sem origem útil na env, vale só o
    | frontend local, falhando fechado em vez de abrir para qualquer site.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS'))),
        fn (string $origin): bool => $origin !== '' && $origin !== '*',
    )) ?: ['http://localhost:3000'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
