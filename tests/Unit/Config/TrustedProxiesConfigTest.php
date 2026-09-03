<?php

declare(strict_types=1);

/**
 * Lê `trusted_proxies` em config/app.php com a env sob controle do teste, para
 * que o valor avaliado seja o do repositório e não o da máquina de quem roda.
 *
 * @param  string|null  $envValue  null representa a variável ausente.
 * @return list<string>
 */
function shippedTrustedProxies(?string $envValue): array
{
    $envKey = 'TRUSTED_PROXIES';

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
        $config = require base_path('config/app.php');

        return array_values((array) $config['trusted_proxies']);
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

// ─── Sem valor útil na env, a lista cai no loopback ──────────────────────────

it('cai no loopback quando a variável não traz endereço algum', function (?string $envValue): void {
    expect(shippedTrustedProxies($envValue))->toBe(['127.0.0.1', '::1']);
})->with([
    'ausente' => [null],
    'vazia' => [''],
    'só espaços' => ['   '],
    'só vírgulas' => [',,,'],
    'vírgulas e espaços' => [' , ,  , '],
]);

it('nunca entrega lista vazia, porque lista vazia faz o TrustProxies confiar em qualquer origem', function (?string $envValue): void {
    expect(shippedTrustedProxies($envValue))->not->toBeEmpty();
})->with([
    'ausente' => [null],
    'vazia' => [''],
    'só espaços' => ['   '],
    'só vírgulas' => [',,,'],
]);

// ─── Lista informada é respeitada ────────────────────────────────────────────

it('usa os endereços declarados na variável em vez do loopback', function (): void {
    expect(shippedTrustedProxies('10.0.0.8,10.0.0.9'))->toBe(['10.0.0.8', '10.0.0.9']);
});

it('descarta espaços em volta de cada endereço da lista', function (): void {
    expect(shippedTrustedProxies(' 10.0.0.8 ,  ::1 '))->toBe(['10.0.0.8', '::1']);
});

it('aceita notação CIDR sem transformá-la', function (): void {
    expect(shippedTrustedProxies('10.0.0.0/8'))->toBe(['10.0.0.0/8']);
});

it('descarta as entradas vazias no meio da lista, reindexando o resultado', function (): void {
    $proxies = shippedTrustedProxies('10.0.0.8,, ,10.0.0.9');

    expect($proxies)->toBe(['10.0.0.8', '10.0.0.9'])
        ->and(array_keys($proxies))->toBe([0, 1]);
});

// ─── A variável está documentada para quem for configurar o ambiente ─────────

it('documenta a variável no .env.example', function (): void {
    expect(file_get_contents(base_path('.env.example')))->toMatch('/^TRUSTED_PROXIES=/m');
});
