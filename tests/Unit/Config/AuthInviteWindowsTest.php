<?php

declare(strict_types=1);

/**
 * Lê a chave em config/auth.php ignorando o .env da máquina, para que o
 * default embarcado no repositório seja o que está sob teste.
 */
function shippedAuthConfig(string $configKey, string $envKey): int
{
    $fromEnvArray = $_ENV[$envKey] ?? null;
    $fromServerArray = $_SERVER[$envKey] ?? null;
    $fromPutenv = getenv($envKey);

    unset($_ENV[$envKey], $_SERVER[$envKey]);
    putenv($envKey);

    try {
        $config = require base_path('config/auth.php');

        return (int) $config[$configKey];
    } finally {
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

function envExampleValue(string $envKey): ?string
{
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines as $line) {
        if (str_starts_with(trim($line), "{$envKey}=")) {
            return trim(explode('=', trim($line), 2)[1]);
        }
    }

    return null;
}

it('parte de quinze minutos de validade e dois minutos de espera na redefinição de senha', function (): void {
    expect(shippedAuthConfig('password_reset_expire_minutes', 'AUTH_PASSWORD_RESET_EXPIRE_MINUTES'))->toBe(15)
        ->and(shippedAuthConfig('password_reset_throttle_seconds', 'AUTH_PASSWORD_RESET_THROTTLE_SECONDS'))->toBe(120);
});

it('documenta no .env.example o mesmo default que a configuração aplica', function (string $configKey, string $envKey): void {
    expect(envExampleValue($envKey))->not->toBeNull()
        ->and((int) envExampleValue($envKey))->toBe(shippedAuthConfig($configKey, $envKey));
})->with([
    'validade da redefinição' => ['password_reset_expire_minutes', 'AUTH_PASSWORD_RESET_EXPIRE_MINUTES'],
    'espera entre pedidos' => ['password_reset_throttle_seconds', 'AUTH_PASSWORD_RESET_THROTTLE_SECONDS'],
    'validade do convite de onboarding' => ['onboarding_invite_expire_hours', 'AUTH_ONBOARDING_INVITE_EXPIRE_HOURS'],
]);
