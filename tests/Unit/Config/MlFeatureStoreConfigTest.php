<?php

declare(strict_types=1);

/** @var array<string, string> chave de configuração => variável de ambiente */
const ML_FEATURE_STORE_ENV_KEYS = [
    'min_completeness' => 'ML_MIN_COMPLETENESS',
    'min_history_days' => 'ML_MIN_HISTORY_DAYS',
];

/**
 * Recarrega config/ml.php com as variáveis da feature store sob controle do
 * teste, para que o default embarcado no repositório — e não o .env da
 * máquina — seja o que está sob asserção.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, mixed>
 */
function mlFeatureStoreConfig(array $overrides = []): array
{
    $saved = [];
    $envKeysToRestore = array_unique(array_merge(array_values(ML_FEATURE_STORE_ENV_KEYS), array_keys($overrides)));

    foreach ($envKeysToRestore as $envKey) {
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
        return require base_path('config/ml.php');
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

it('fixa o feature_version em v3 e ignora variável de ambiente', function (): void {
    expect(mlFeatureStoreConfig()['feature_version'])->toBe('v3')
        ->and(mlFeatureStoreConfig(['ML_FEATURE_VERSION' => 'nunca-produzido-pelo-codigo'])['feature_version'])->toBe('v3');
});

it('parte de 0.8 de completude mínima e 90 dias de histórico mínimo, ambos tipados', function (): void {
    $config = mlFeatureStoreConfig();

    expect($config['min_completeness'])->toBe(0.8)->toBeFloat()
        ->and($config['min_history_days'])->toBe(90)->toBeInt();
});

it('lê a completude e o histórico mínimos das variáveis de ambiente correspondentes', function (): void {
    $config = mlFeatureStoreConfig([
        'ML_MIN_COMPLETENESS' => '0.5',
        'ML_MIN_HISTORY_DAYS' => '30',
    ]);

    expect($config['min_completeness'])->toBe(0.5)
        ->and($config['min_history_days'])->toBe(30);
});
