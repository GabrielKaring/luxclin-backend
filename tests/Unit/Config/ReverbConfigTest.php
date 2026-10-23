<?php

declare(strict_types=1);

function shippedReverbAllowedOrigins(?string $frontendUrl): array
{
    $envKey = 'APP_FRONTEND_URL';

    $fromEnvArray = $_ENV[$envKey] ?? null;
    $fromServerArray = $_SERVER[$envKey] ?? null;
    $fromPutenv = getenv($envKey);

    unset($_ENV[$envKey], $_SERVER[$envKey]);
    putenv($envKey);

    if ($frontendUrl !== null) {
        $_ENV[$envKey] = $frontendUrl;
        $_SERVER[$envKey] = $frontendUrl;
        putenv("{$envKey}={$frontendUrl}");
    }

    try {
        $config = require base_path('config/reverb.php');

        return $config['apps']['apps'][0]['allowed_origins'];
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

it('aceita no WebSocket só o host do frontend, sem esquema, porta nem caminho', function (): void {
    expect(shippedReverbAllowedOrigins('https://web.luxclin.app.br:8443/agenda'))->toBe(['web.luxclin.app.br']);
});

it('cai no frontend local, e não no curinga, quando o APP_FRONTEND_URL não está definido', function (): void {
    expect(shippedReverbAllowedOrigins(null))->toBe(['localhost']);
});
