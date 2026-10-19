<?php

declare(strict_types=1);

function shippedEnforceModules(array $env): bool
{
    $keys = ['APP_ENV', 'BILLING_ENFORCE_MODULES'];
    $saved = [];

    foreach ($keys as $key) {
        $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);

        if (array_key_exists($key, $env)) {
            $_ENV[$key] = $env[$key];
            $_SERVER[$key] = $env[$key];
            putenv("{$key}={$env[$key]}");
        }
    }

    try {
        $config = require base_path('config/billing.php');

        return $config['enforce_modules'];
    } finally {
        foreach ($saved as $key => [$fromEnvArray, $fromServerArray, $fromPutenv]) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            if ($fromEnvArray !== null) {
                $_ENV[$key] = $fromEnvArray;
            }

            if ($fromServerArray !== null) {
                $_SERVER[$key] = $fromServerArray;
            }

            if ($fromPutenv !== false) {
                putenv("{$key}={$fromPutenv}");
            }
        }
    }
}

it('liga a limitação de módulos por plano em produção e a desliga fora dela, salvo valor explícito', function (array $env, bool $expected): void {
    expect(shippedEnforceModules($env))->toBe($expected);
})->with([
    'produção sem a variável' => [['APP_ENV' => 'production'], true],
    'produção com a variável vazia' => [['APP_ENV' => 'production', 'BILLING_ENFORCE_MODULES' => ''], true],
    'produção desligada de propósito' => [['APP_ENV' => 'production', 'BILLING_ENFORCE_MODULES' => 'false'], false],
    'ambiente local sem a variável' => [['APP_ENV' => 'local'], false],
    'ambiente local ligado de propósito' => [['APP_ENV' => 'local', 'BILLING_ENFORCE_MODULES' => 'true'], true],
]);
