<?php

declare(strict_types=1);

/** @var array<string, string> chave de configuração => variável de ambiente */
const ROUTE_THROTTLE_ENV_KEYS = [
    'write_per_minute' => 'AUTH_ROUTE_THROTTLE_WRITE_PER_MINUTE',
    'upload_per_minute' => 'AUTH_ROUTE_THROTTLE_UPLOAD_PER_MINUTE',
    'export_per_minute' => 'AUTH_ROUTE_THROTTLE_EXPORT_PER_MINUTE',
    'export_per_hour' => 'AUTH_ROUTE_THROTTLE_EXPORT_PER_HOUR',
    'read_per_minute' => 'AUTH_ROUTE_THROTTLE_READ_PER_MINUTE',
];

/**
 * Recarrega config/auth.php com as variáveis do teto de rota sob controle do
 * teste, para que o default embarcado no repositório — e não o .env da
 * máquina — seja o que está sob asserção.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, mixed>
 */
function routeThrottleConfig(array $overrides = []): array
{
    $saved = [];

    foreach (ROUTE_THROTTLE_ENV_KEYS as $envKey) {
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
        $config = require base_path('config/auth.php');

        return $config['route_throttle'] ?? [];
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

/** Lê o valor documentado no .env.example, sem depender de outro arquivo de teste. */
function routeThrottleEnvExampleValue(string $envKey): ?string
{
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines as $line) {
        if (str_starts_with(trim($line), "{$envKey}=")) {
            return trim(explode('=', trim($line), 2)[1]);
        }
    }

    return null;
}

it('expõe cada teto de rota como inteiro', function (string $configKey) {
    expect(routeThrottleConfig()[$configKey])->toBeInt();
})->with([
    'write_per_minute',
    'upload_per_minute',
    'export_per_minute',
    'export_per_hour',
    'read_per_minute',
]);

it('lê cada teto da variável de ambiente correspondente', function (string $configKey, string $envKey) {
    expect(routeThrottleConfig([$envKey => '77'])[$configKey])->toBe(77);
})->with([
    'escrita por minuto' => ['write_per_minute', 'AUTH_ROUTE_THROTTLE_WRITE_PER_MINUTE'],
    'upload por minuto' => ['upload_per_minute', 'AUTH_ROUTE_THROTTLE_UPLOAD_PER_MINUTE'],
    'exportação por minuto' => ['export_per_minute', 'AUTH_ROUTE_THROTTLE_EXPORT_PER_MINUTE'],
    'exportação por hora' => ['export_per_hour', 'AUTH_ROUTE_THROTTLE_EXPORT_PER_HOUR'],
    'leitura por minuto' => ['read_per_minute', 'AUTH_ROUTE_THROTTLE_READ_PER_MINUTE'],
]);

it('documenta no .env.example o mesmo default que a configuração aplica', function (string $configKey, string $envKey) {
    $exampleValue = routeThrottleEnvExampleValue($envKey);

    expect($exampleValue)->not->toBeNull()
        ->and(routeThrottleConfig([$envKey => $exampleValue])[$configKey])
        ->toBe(routeThrottleConfig()[$configKey]);
})->with([
    'escrita por minuto' => ['write_per_minute', 'AUTH_ROUTE_THROTTLE_WRITE_PER_MINUTE'],
    'upload por minuto' => ['upload_per_minute', 'AUTH_ROUTE_THROTTLE_UPLOAD_PER_MINUTE'],
    'exportação por minuto' => ['export_per_minute', 'AUTH_ROUTE_THROTTLE_EXPORT_PER_MINUTE'],
    'exportação por hora' => ['export_per_hour', 'AUTH_ROUTE_THROTTLE_EXPORT_PER_HOUR'],
    'leitura por minuto' => ['read_per_minute', 'AUTH_ROUTE_THROTTLE_READ_PER_MINUTE'],
]);
