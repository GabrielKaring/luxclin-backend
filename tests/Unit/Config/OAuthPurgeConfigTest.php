<?php

declare(strict_types=1);

use Laravel\Passport\Passport;

/** @var array<string, string> chave de configuração => variável de ambiente */
const OAUTH_PURGE_ENV_KEYS = [
    'retention_hours' => 'AUTH_OAUTH_PURGE_RETENTION_HOURS',
    'min_interval_minutes' => 'AUTH_OAUTH_PURGE_MIN_INTERVAL_MINUTES',
];

/**
 * @param  array<string, string>  $overrides
 * @return array<string, int>
 */
function shippedOAuthPurgeConfig(array $overrides = []): array
{
    $saved = [];

    foreach (OAUTH_PURGE_ENV_KEYS as $envKey) {
        $saved[$envKey] = [
            'env' => $_ENV[$envKey] ?? null,
            'server' => $_SERVER[$envKey] ?? null,
            'putenv' => getenv($envKey),
        ];

        unset($_ENV[$envKey], $_SERVER[$envKey]);
        putenv($envKey);
    }

    foreach ($overrides as $envKey => $value) {
        $_ENV[$envKey] = $value;
        $_SERVER[$envKey] = $value;
        putenv("{$envKey}={$value}");
    }

    try {
        return (require base_path('config/auth.php'))['oauth_purge'] ?? [];
    } finally {
        foreach ($saved as $envKey => $previous) {
            unset($_ENV[$envKey], $_SERVER[$envKey]);
            putenv($envKey);

            if ($previous['env'] !== null) {
                $_ENV[$envKey] = $previous['env'];
            }

            if ($previous['server'] !== null) {
                $_SERVER[$envKey] = $previous['server'];
            }

            if ($previous['putenv'] !== false) {
                putenv("{$envKey}={$previous['putenv']}");
            }
        }
    }
}

function oauthPurgeEnvExampleValue(string $envKey): ?string
{
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines as $line) {
        if (str_starts_with(trim($line), "{$envKey}=")) {
            return trim(explode('=', trim($line), 2)[1]);
        }
    }

    return null;
}

function refreshTokenLifetimeInHours(): int
{
    $now = now();

    return (int) round($now->diffInHours($now->copy()->add(Passport::refreshTokensExpireIn()), false));
}

it('parte de sete dias de retenção e de uma hora entre expurgos', function (): void {
    $config = shippedOAuthPurgeConfig();

    expect($config['retention_hours'])->toBe(168)
        ->and($config['min_interval_minutes'])->toBe(60);
});

it('retém a linha vencida por pelo menos a validade do refresh token', function (): void {
    expect(shippedOAuthPurgeConfig()['retention_hours'])
        ->toBeGreaterThanOrEqual(refreshTokenLifetimeInHours());
});

it('documenta no .env.example o mesmo default que a configuração aplica', function (string $configKey, string $envKey): void {
    expect(oauthPurgeEnvExampleValue($envKey))->not->toBeNull()
        ->and(shippedOAuthPurgeConfig([$envKey => oauthPurgeEnvExampleValue($envKey)])[$configKey])
        ->toBe(shippedOAuthPurgeConfig()[$configKey]);
})->with([
    'janela de retenção' => ['retention_hours', 'AUTH_OAUTH_PURGE_RETENTION_HOURS'],
    'intervalo entre expurgos' => ['min_interval_minutes', 'AUTH_OAUTH_PURGE_MIN_INTERVAL_MINUTES'],
]);
