<?php

declare(strict_types=1);

function shippedCorsAllowedOrigins(?string $envValue): array
{
    $envKey = 'CORS_ALLOWED_ORIGINS';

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
        $config = require base_path('config/cors.php');

        return $config['allowed_origins'];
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

it('cai no frontend local quando a variável não traz origem útil', function (?string $envValue): void {
    expect(shippedCorsAllowedOrigins($envValue))->toBe(['http://localhost:3000']);
})->with([
    'ausente' => [null],
    'vazia' => [''],
    'curinga' => ['*'],
    'curinga com espaços e vírgula' => [' * , '],
]);

it('descarta o curinga e os espaços, mantendo as demais origens da lista', function (): void {
    expect(shippedCorsAllowedOrigins(' https://a.example , *,https://b.example ,'))
        ->toBe(['https://a.example', 'https://b.example']);
});

it('documenta a variável no .env.example', function (): void {
    expect(file_get_contents(base_path('.env.example')))->toMatch('/^CORS_ALLOWED_ORIGINS=/m');
});
