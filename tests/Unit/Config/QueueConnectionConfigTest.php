<?php

declare(strict_types=1);

const QUEUE_WIRING_ENV_KEYS = [
    'QUEUE_CONNECTION',
    'REDIS_QUEUE_CONNECTION',
    'REDIS_QUEUE',
    'REDIS_QUEUE_RETRY_AFTER',
    'REDIS_URL',
    'REDIS_HOST',
    'REDIS_PORT',
    'REDIS_PASSWORD',
    'REDIS_DB',
    'REDIS_CACHE_DB',
    'REDIS_QUEUE_URL',
    'REDIS_QUEUE_HOST',
    'REDIS_QUEUE_PORT',
    'REDIS_QUEUE_PASSWORD',
    'REDIS_QUEUE_DB',
];

function shippedConfigFile(string $file, array $overrides = []): array
{
    $saved = [];

    foreach (QUEUE_WIRING_ENV_KEYS as $envKey) {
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
        return require base_path("config/{$file}.php");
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

function shippedRedisConnections(array $overrides = []): array
{
    $redis = shippedConfigFile('database', $overrides)['redis'];

    unset($redis['client'], $redis['options']);

    return $redis;
}

function queueEnvExampleValues(): array
{
    $values = [];

    foreach (file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);

        if (str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);

        if (in_array($key, QUEUE_WIRING_ENV_KEYS, true)) {
            $values[$key] = trim($value);
        }
    }

    return $values;
}

describe('fila padrão da aplicação', function (): void {
    it('enfileira no Redis, e não em tabela do banco', function (): void {
        expect(shippedConfigFile('queue')['default'])->toBe('redis');
    });

    it('roda a suíte de testes no driver sync, sem exigir Redis no ambiente', function (): void {
        expect(config('queue.default'))->toBe('sync');
    });
});

describe('fiação entre config/queue.php e config/database.php', function (): void {
    it('aponta a fila para uma conexão Redis que existe em config/database.php', function (): void {
        $connection = shippedConfigFile('queue')['connections']['redis']['connection'];

        expect(shippedRedisConnections())->toHaveKey($connection);
    });

    it('aponta para uma conexão existente também com os valores documentados no .env.example', function (): void {
        $documented = queueEnvExampleValues();
        $connection = shippedConfigFile('queue', $documented)['connections']['redis']['connection'];

        expect(shippedConfigFile('queue', $documented)['default'])->toBe('redis')
            ->and(shippedRedisConnections($documented))->toHaveKey($connection);
    });
});

describe('isolamento do Redis da fila', function (): void {
    it('mantém a fila num banco Redis diferente do cache e do default', function (): void {
        $databases = array_column(shippedRedisConnections(), 'database');

        expect($databases)->toHaveCount(count(array_unique($databases)));
    });

    it('não faz a fila herdar o host do Redis compartilhado', function (): void {
        $connections = shippedRedisConnections(['REDIS_HOST' => 'redis-do-cache']);

        expect($connections['queue']['host'])->not->toBe('redis-do-cache');
    });

    it('espera mais que o timeout do worker antes de devolver o job para a fila', function (): void {
        $workerTimeoutSeconds = 60;

        expect(shippedConfigFile('queue')['connections']['redis']['retry_after'])
            ->toBeGreaterThan($workerTimeoutSeconds);
    });
});
