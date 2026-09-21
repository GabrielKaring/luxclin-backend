<?php

declare(strict_types=1);

/**
 * Lê `mail.from` e `mail.brand` em config/mail.php com a env sob controle do
 * teste, para que o valor avaliado seja o do repositório e não o herdado do
 * processo de teste (que já tem config() montado no boot e não reage a
 * mudanças em $_ENV).
 */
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

it('usa por padrão a mesma caixa de suporte como remetente, e não um endereço no-reply', function (): void {
    $addresses = shippedMailAddresses(null, null);

    expect($addresses['from'])->toBe($addresses['support'])
        ->and($addresses['from'])->not->toContain('no-reply')
        ->and($addresses['from'])->not->toContain('noreply');
});
