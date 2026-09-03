<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Symfony\Component\Yaml\Yaml;

function dockerComposeServices(): array
{
    return Yaml::parseFile(base_path('docker-compose.yml'))['services'];
}

function decisionOneYamlBlocks(): array
{
    $doc = file_get_contents(base_path('docs/arquitetura/09-fila-e-worker.md'));

    preg_match_all('/```yaml\n(.*?)\n```/s', $doc, $matches);

    return array_map(fn (string $block): array => Yaml::parse($block), $matches[1]);
}

function parseWorkerCommand(array $command): array
{
    $flags = [];

    foreach (array_slice($command, 4) as $token) {
        if (! str_starts_with($token, '--')) {
            continue;
        }

        $token = substr($token, 2);

        if (str_contains($token, '=')) {
            [$key, $value] = explode('=', $token, 2);
            $flags[$key] = $value;
        } else {
            $flags[$token] = true;
        }
    }

    return [
        'connection' => $command[3] ?? null,
        'flags' => $flags,
    ];
}

function parseRedisCommand(array $command): array
{
    $flags = [];
    $tokens = array_slice($command, 1);

    for ($i = 0; $i < count($tokens); $i++) {
        if (str_starts_with($tokens[$i], '--')) {
            $flags[substr($tokens[$i], 2)] = $tokens[$i + 1] ?? null;
        }
    }

    return $flags;
}

function queueRedisRetryAfterFromDisk(): int
{
    $envKey = 'REDIS_QUEUE_RETRY_AFTER';

    $saved = [
        'env' => $_ENV[$envKey] ?? null,
        'server' => $_SERVER[$envKey] ?? null,
        'putenv' => getenv($envKey),
    ];

    unset($_ENV[$envKey], $_SERVER[$envKey]);
    putenv($envKey);

    try {
        $config = require base_path('config/queue.php');

        return $config['connections']['redis']['retry_after'];
    } finally {
        unset($_ENV[$envKey], $_SERVER[$envKey]);
        putenv($envKey);

        if ($saved['env'] !== null) {
            $_ENV[$envKey] = $saved['env'];
        }

        if ($saved['server'] !== null) {
            $_SERVER[$envKey] = $saved['server'];
        }

        if ($saved['putenv'] !== false) {
            putenv("{$envKey}={$saved['putenv']}");
        }
    }
}

it('mantém --timeout do worker abaixo do stop_grace_period, que fica abaixo do retry_after da fila redis', function (): void {
    $worker = dockerComposeServices()['worker'];
    $flags = parseWorkerCommand($worker['command'])['flags'];

    $timeout = (int) $flags['timeout'];
    $stopGracePeriod = (int) rtrim((string) $worker['stop_grace_period'], 's');
    $retryAfter = queueRedisRetryAfterFromDisk();

    expect($timeout)->toBeLessThan($stopGracePeriod)
        ->and($stopGracePeriod)->toBeLessThan($retryAfter);
});

it('mantém a soma do intervalo de heartbeat, do read_timeout do Redis e do --timeout do worker abaixo do TTL do heartbeat, para não marcar como stale um worker que só está lento para responder', function (): void {
    $flags = parseWorkerCommand(dockerComposeServices()['worker']['command'])['flags'];

    $timeout = (int) $flags['timeout'];
    $queueConfig = require base_path('config/queue.php');
    $databaseConfig = require base_path('config/database.php');

    $heartbeatInterval = (int) $queueConfig['heartbeat']['interval'];
    $heartbeatTtl = (int) $queueConfig['heartbeat']['ttl'];
    $readTimeout = (float) $databaseConfig['redis']['queue']['read_timeout'];

    expect($heartbeatInterval + $readTimeout + $timeout)->toBeLessThan($heartbeatTtl);
});

it('mantém o read_timeout do Redis acima do block_for da fila, para não girar em erro no pop com o heartbeat ainda batendo', function (): void {
    $queueConfig = require base_path('config/queue.php');
    $databaseConfig = require base_path('config/database.php');

    $blockFor = $queueConfig['connections']['redis']['block_for'];
    $readTimeout = (float) $databaseConfig['redis']['queue']['read_timeout'];

    expect($blockFor === null || (float) $blockFor < $readTimeout)->toBeTrue();
});

it('declara uma lista de --backoff com um valor a menos que --tries, porque o último seria inalcançável', function (): void {
    $flags = parseWorkerCommand(dockerComposeServices()['worker']['command'])['flags'];

    $tries = (int) $flags['tries'];
    $backoffValues = explode(',', $flags['backoff']);

    expect($backoffValues)->toHaveCount($tries - 1);
});

it('não fixa --queue no comando do worker, para não divergir da fila que a aplicação despacha', function (): void {
    $flags = parseWorkerCommand(dockerComposeServices()['worker']['command'])['flags'];

    expect($flags)->not->toHaveKey('queue');
});

it('faz o worker sair por --memory antes do limite de memória do próprio container', function (): void {
    $worker = dockerComposeServices()['worker'];
    $flags = parseWorkerCommand($worker['command'])['flags'];

    $workerMemoryFlag = (int) $flags['memory'];
    $containerLimit = (int) rtrim((string) $worker['deploy']['resources']['limits']['memory'], 'M');

    expect($workerMemoryFlag)->toBeLessThan($containerLimit);
});

it('mantém o maxmemory do Redis abaixo do limite do container, com noeviction e persistência ligada', function (): void {
    $redis = dockerComposeServices()['redis'];
    $flags = parseRedisCommand($redis['command']);

    $maxMemory = (int) rtrim((string) $flags['maxmemory'], 'mb');
    $containerLimit = (int) rtrim((string) $redis['deploy']['resources']['limits']['memory'], 'M');

    expect($maxMemory)->toBeLessThan($containerLimit)
        ->and($flags['maxmemory-policy'])->toBe('noeviction')
        ->and($flags['appendonly'])->toBe('yes');
});

it('mantém os flags do worker, o stop_grace_period e o limite de memória iguais entre o compose local e o bloco de produção do doc', function (): void {
    $composeWorker = dockerComposeServices()['worker'];
    $docWorker = decisionOneYamlBlocks()[1]['worker'];

    $composeFlags = parseWorkerCommand($composeWorker['command'])['flags'];
    $docFlags = parseWorkerCommand($docWorker['command'])['flags'];

    expect($composeFlags)->toBe($docFlags)
        ->and((int) rtrim((string) $composeWorker['stop_grace_period'], 's'))
        ->toBe((int) rtrim((string) $docWorker['stop_grace_period'], 's'))
        ->and($composeWorker['deploy']['resources']['limits']['memory'])
        ->toBe($docWorker['deploy']['resources']['limits']['memory']);
});

it('mantém maxmemory, maxmemory-policy e appendonly do Redis iguais entre o compose local e o bloco de produção do doc', function (): void {
    $composeRedis = dockerComposeServices()['redis'];
    $docRedis = decisionOneYamlBlocks()[0]['redis'];

    $composeFlags = Arr::only(parseRedisCommand($composeRedis['command']), ['maxmemory', 'maxmemory-policy', 'appendonly']);
    $docFlags = Arr::only(parseRedisCommand($docRedis['command']), ['maxmemory', 'maxmemory-policy', 'appendonly']);

    expect($composeFlags)->toBe($docFlags);
});
