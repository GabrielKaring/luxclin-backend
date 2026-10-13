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

    /*
    |--------------------------------------------------------------------------
    | Serviço de análise preditiva
    |--------------------------------------------------------------------------
    |
    | Endereço e credencial que o backend usa ao chamar o serviço de ML. O token
    | vai como `Authorization: Bearer` e é um dos valores aceitos pelo
    | `ML_SERVICE_TOKEN` daquele serviço, que aceita mais de um para a troca do
    | segredo em duas etapas; aqui fica só o que está em uso. O timeout, em
    | segundos, é o teto da consulta inteira, sem nova tentativa, e nunca fica
    | abaixo de 1: no cliente HTTP, 0 é esperar sem limite.
    |
    | Não confundir com o `ML_FEATURE_STORE_TOKEN` de `config/ml.php`, que é o
    | sentido oposto: a credencial que o serviço de ML apresenta ao backend.
    |
    */
    'ml_service' => [
        'url' => env('ML_SERVICE_URL'),
        'token' => env('ML_SERVICE_TOKEN'),
        'timeout' => max(1, (int) (env('ML_SERVICE_TIMEOUT') ?: 5)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateway de pagamento (AbacatePay)
    |--------------------------------------------------------------------------
    |
    | O mesmo endereço atende produção e Dev Mode: quem decide o ambiente é a
    | chave. `dev_mode` é o ambiente esperado das respostas do gateway, e uma
    | resposta do outro ambiente é recusada como indisponibilidade (chave
    | trocada). Sem valor booleano, só a produção espera respostas reais. O
    | timeout, em segundos, vale para cada chamada, sem nova tentativa.
    |
    */
    'abacatepay' => [
        'url' => env('ABACATEPAY_URL') ?: 'https://api.abacatepay.com/v2',
        'key' => env('ABACATEPAY_API_KEY'),
        'dev_mode' => in_array(env('ABACATEPAY_DEV_MODE'), [null, ''], true)
            ? env('APP_ENV', 'production') !== 'production'
            : filter_var(env('ABACATEPAY_DEV_MODE'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
        'timeout' => max(1, (int) (env('ABACATEPAY_TIMEOUT') ?: 10)),
        'webhook_secret' => env('ABACATEPAY_WEBHOOK_SECRET'),
        'webhook_public_key' => env('ABACATEPAY_WEBHOOK_PUBLIC_KEY') ?: 't9dXRhHHo3yDEj5pVDYz0frf7q6bMKyMRmxxCPIPp3RCplBfXRxqlC6ZpiWmOqj4L63qEaeUOtrCI8P0VMUgo6iIga2ri9ogaHFs0WIIywSMg0q7RmBfybe1E5XJcfC4IW3alNqym0tXoAKkzvfEjZxV6bE0oG2zJrNNYmUCKZyV0KZ3JS8Votf9EAWWYdiDkMkpbMdPggfh1EqHlVkMiTady6jOR3hyzGEHrIz2Ret0xHKMbiqkr9HS1JhNHDX9',
    ],

];
