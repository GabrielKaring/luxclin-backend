<?php

declare(strict_types=1);

use Knuckles\Scribe\Extracting\Strategies\Responses\ResponseCalls;

/**
 * @param  array<string, string>  $overrides
 * @return array<string, mixed>
 */
function shippedScribeConfig(array $overrides = []): array
{
    $envKeys = ['APP_NAME', 'APP_URL', 'SCRIBE_BASE_URL'];
    $saved = [];

    foreach ($envKeys as $envKey) {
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
        return require base_path('config/scribe.php');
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

/**
 * @param  array<string, mixed>  $config
 * @return string|array{0: string, 1: array<string, mixed>}
 */
function responsesStrategyTuple(array $config): string|array
{
    foreach ($config['strategies']['responses'] as $strategy) {
        $name = is_string($strategy) ? $strategy : $strategy[0];

        if ($name === ResponseCalls::class) {
            return $strategy;
        }
    }

    throw new RuntimeException('Estratégia ResponseCalls não encontrada em scribe.strategies.responses.');
}

describe('geração estática da documentação', function (): void {
    it('gera a spec como página estática versionável, não como rota Laravel', function (): void {
        expect(shippedScribeConfig()['type'])->toBe('static');
    });

    it('escreve a spec em docs/api, onde o git a versiona', function (): void {
        expect(shippedScribeConfig()['static']['output_path'])->toBe('docs/api');
    });
});

describe('chamada viva desligada', function (): void {
    it('exclui todas as rotas da ResponseCalls via except, não via only vazio', function (): void {
        [, $settings] = responsesStrategyTuple(shippedScribeConfig());

        expect($settings['except'] ?? [])->toBe(['*'])
            ->and($settings['only'] ?? [])->toBe([]);
    });
});

describe('title e base_url independem do ambiente', function (): void {
    it('mantém o title fixo mesmo quando APP_NAME muda', function (): void {
        $default = shippedScribeConfig()['title'];
        $comOutroNome = shippedScribeConfig(['APP_NAME' => 'Outro Nome Qualquer'])['title'];

        expect($comOutroNome)->toBe($default);
    });

    it('mantém o base_url fixo mesmo quando APP_URL muda', function (): void {
        $default = shippedScribeConfig()['base_url'];
        $comOutraUrl = shippedScribeConfig(['APP_URL' => 'https://outra-maquina.exemplo'])['base_url'];

        expect($comOutraUrl)->toBe($default);
    });

    it('permite sobrescrever o base_url explicitamente via SCRIBE_BASE_URL', function (): void {
        $config = shippedScribeConfig(['SCRIBE_BASE_URL' => 'https://docs.luxclin.example']);

        expect($config['base_url'])->toBe('https://docs.luxclin.example');
    });

    it('cai no default quando SCRIBE_BASE_URL está declarada mas vazia, como no .env.example', function (): void {
        $config = shippedScribeConfig(['SCRIBE_BASE_URL' => '']);

        expect($config['base_url'])->toBe('http://localhost');
    });
});
