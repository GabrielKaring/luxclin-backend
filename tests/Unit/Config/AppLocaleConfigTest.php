<?php

declare(strict_types=1);

/**
 * Lê `locale` em config/app.php com a env sob controle do teste, para que o
 * valor avaliado seja o do repositório e não o herdado do processo de teste
 * (que já tem config() montado no boot e não reage a mudanças em $_ENV).
 */
function shippedAppLocale(?string $envValue): string
{
    $envKey = 'APP_LOCALE';

    $fromEnvArray = $_ENV[$envKey] ?? null;
    $fromServerArray = $_SERVER[$envKey] ?? null;
    $fromPutenv = getenv($envKey);

    unset($_ENV[$envKey], $_SERVER[$envKey]);
    putenv($envKey);

    if ($envValue !== null) {
        $_ENV[$envKey] = $envValue;
        $_SERVER[$envKey] = $envValue;
        putenv("{$envKey}={$envValue}");
    }

    try {
        $config = require base_path('config/app.php');

        return (string) $config['locale'];
    } finally {
        unset($_ENV[$envKey], $_SERVER[$envKey]);
        putenv($envKey);

        if ($fromEnvArray !== null) {
            $_ENV[$envKey] = $fromEnvArray;
        }

        if ($fromServerArray !== null) {
            $_SERVER[$envKey] = $fromServerArray;
        }

        if ($fromPutenv !== false) {
            putenv("{$envKey}={$fromPutenv}");
        }
    }
}

it('cai em pt_BR quando APP_LOCALE não está definida, para que as mensagens de validação saiam em português', function (): void {
    expect(shippedAppLocale(null))->toBe('pt_BR');
});

it('respeita APP_LOCALE quando o ambiente a declara explicitamente', function (): void {
    expect(shippedAppLocale('en'))->toBe('en');
});
