<?php

declare(strict_types=1);

const ML_SERVICE_CLIENT_ENV_KEYS = ['ML_SERVICE_URL', 'ML_SERVICE_TOKEN', 'ML_SERVICE_TIMEOUT', 'ML_FEATURE_STORE_TOKEN'];

/**
 * @param  array<string, string>  $overrides
 * @return array{services: array<string, mixed>, ml: array<string, mixed>}
 */
function mlServiceClientConfig(array $overrides = []): array
{
    $saved = [];

    foreach (ML_SERVICE_CLIENT_ENV_KEYS as $envKey) {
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
        return [
            'services' => require base_path('config/services.php'),
            'ml' => require base_path('config/ml.php'),
        ];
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

it('lê o endereço e o token do serviço de ML das variáveis de ambiente', function (): void {
    $config = mlServiceClientConfig([
        'ML_SERVICE_URL' => 'http://ml.interno:8001',
        'ML_SERVICE_TOKEN' => 'token-do-cliente',
    ]);

    expect($config['services']['ml_service'])->toBe([
        'url' => 'http://ml.interno:8001',
        'token' => 'token-do-cliente',
        'timeout' => 5,
    ]);
});

it('deixa endereço e token nulos quando as variáveis não existem, sem default embarcado', function (): void {
    expect(mlServiceClientConfig()['services']['ml_service'])->toBe([
        'url' => null,
        'token' => null,
        'timeout' => 5,
    ]);
});

it('nunca deixa o timeout do cliente do ML abaixo de um segundo, porque zero no cliente HTTP é esperar sem limite', function (string $envValue, int $expected): void {
    expect(mlServiceClientConfig(['ML_SERVICE_TIMEOUT' => $envValue])['services']['ml_service']['timeout'])->toBe($expected);
})->with([
    'vazio cai no default' => ['', 5],
    'zero cai no default' => ['0', 5],
    'não numérico' => ['abc', 1],
    'negativo' => ['-1', 1],
    'fração de segundo' => ['0.5', 1],
    'valor válido é respeitado' => ['3', 3],
]);

it('não preenche o token do cliente do ML com o token da feature store, nem o contrário', function (): void {
    $onlyClientToken = mlServiceClientConfig(['ML_SERVICE_TOKEN' => 'token-do-cliente']);
    $onlyFeatureStoreToken = mlServiceClientConfig(['ML_FEATURE_STORE_TOKEN' => 'token-da-feature-store']);

    expect($onlyClientToken['ml']['internal_token'])->toBeNull()
        ->and($onlyFeatureStoreToken['services']['ml_service']['token'])->toBeNull();
});

it('declara a variável vazia no .env.example, sem segredo versionado', function (string $envKey): void {
    expect(file_get_contents(base_path('.env.example')))->toMatch("/^{$envKey}=\$/m");
})->with(['ML_SERVICE_URL', 'ML_SERVICE_TOKEN']);
