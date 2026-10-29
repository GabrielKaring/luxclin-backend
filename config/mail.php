<?php

$supportAddress = env('MAIL_SUPPORT_ADDRESS', 'luxclin.app@gmail.com');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" and "Reply-To" Addresses
    |--------------------------------------------------------------------------
    |
    | Todo e-mail sai do noreply do domínio verificado e, por padrão, responde
    | para a caixa de suporte do subcopy: o corpo convida a responder, e
    | responder precisa chegar em alguém. O lembrete de atendimento responde
    | para o e-mail da clínica, quando ela tem um válido
    | (docs/arquitetura/21-lembrete-e-confirmacao-por-email.md, "O Reply-To").
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'noreply@luxclin.app.br'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

    'reply_to' => [
        'address' => $supportAddress,
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Markdown Mail Settings
    |--------------------------------------------------------------------------
    |
    | O tema vive junto das views publicadas, em
    | resources/views/vendor/mail/html/themes.
    |
    */

    'markdown' => [
        'theme' => 'luxclin',

        'paths' => [
            resource_path('views/vendor/mail'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Identidade nos e-mails
    |--------------------------------------------------------------------------
    |
    | O que varia por ambiente fica aqui; o nome e a assinatura da marca ficam
    | na view. A linha legal só é impressa quando preenchida.
    |
    */

    'brand' => [
        'support_address' => $supportAddress,
        'legal_line' => env('MAIL_LEGAL_LINE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Entregabilidade
    |--------------------------------------------------------------------------
    |
    | Por quantas horas uma devolução transitória (caixa cheia, autorresposta)
    | segura o endereço. Devolução permanente e reclamação de spam não usam
    | prazo: bloqueiam até alguém desfazer.
    |
    */

    'deliverability' => [
        'transient_block_hours' => (int) env('MAIL_TRANSIENT_BLOCK_HOURS', 72),
    ],

    /*
    |--------------------------------------------------------------------------
    | Orçamento do lembrete de atendimento
    |--------------------------------------------------------------------------
    |
    | Tetos de e-mails enviados no dia e no mês, contados no fuso de São Paulo
    | e somando todo e-mail que sai. O lembrete só sai abaixo dos dois; os
    | e-mails do sistema não consultam o orçamento.
    |
    */

    'reminder_budget' => [
        'daily_limit' => (int) env('MAIL_REMINDER_DAILY_LIMIT', 60),
        'monthly_limit' => (int) env('MAIL_REMINDER_MONTHLY_LIMIT', 2400),
    ],

];
