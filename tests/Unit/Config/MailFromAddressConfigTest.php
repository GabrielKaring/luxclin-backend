<?php

declare(strict_types=1);

function shippedMailAddresses(?string $fromAddress, ?string $supportAddress): array
{
    $envKeys = ['MAIL_FROM_ADDRESS', 'MAIL_SUPPORT_ADDRESS'];
    $envValues = ['MAIL_FROM_ADDRESS' => $fromAddress, 'MAIL_SUPPORT_ADDRESS' => $supportAddress];

    $backup = [];

    foreach ($envKeys as $envKey) {
        $backup[$envKey] = [
            'env' => $_ENV[$envKey] ?? null,
            'server' => $_SERVER[$envKey] ?? null,
            'putenv' => getenv($envKey),
        ];

        unset($_ENV[$envKey], $_SERVER[$envKey]);
        putenv($envKey);

        if ($envValues[$envKey] !== null) {
            $_ENV[$envKey] = $envValues[$envKey];
            $_SERVER[$envKey] = $envValues[$envKey];
            putenv("{$envKey}={$envValues[$envKey]}");
        }
    }

    try {
        $config = require base_path('config/mail.php');

        return [
            'from' => (string) $config['from']['address'],
            'reply_to' => (string) $config['reply_to']['address'],
            'support' => (string) $config['brand']['support_address'],
        ];
    } finally {
        foreach ($envKeys as $envKey) {
            unset($_ENV[$envKey], $_SERVER[$envKey]);
            putenv($envKey);

            if ($backup[$envKey]['env'] !== null) {
                $_ENV[$envKey] = $backup[$envKey]['env'];
            }

            if ($backup[$envKey]['server'] !== null) {
                $_SERVER[$envKey] = $backup[$envKey]['server'];
            }

            if ($backup[$envKey]['putenv'] !== false) {
                putenv("{$envKey}={$backup[$envKey]['putenv']}");
            }
        }
    }
}

it('envia por padrão do noreply do domínio e responde para a caixa de suporte', function (): void {
    expect(shippedMailAddresses(null, null))->toBe([
        'from' => 'noreply@luxclin.app.br',
        'reply_to' => 'luxclin.app@gmail.com',
        'support' => 'luxclin.app@gmail.com',
    ]);
});

it('faz o Reply-To e o suporte do rodapé seguirem a mesma variável, independente do remetente', function (): void {
    expect(shippedMailAddresses('envio@clinica.example', 'atendimento@clinica.example'))->toBe([
        'from' => 'envio@clinica.example',
        'reply_to' => 'atendimento@clinica.example',
        'support' => 'atendimento@clinica.example',
    ]);
});
