<?php

declare(strict_types=1);

/** @var array<string, string> chave de configuração => variável de ambiente */
const LOGIN_THROTTLE_ENV_KEYS = [
    'max_attempts' => 'AUTH_LOGIN_MAX_ATTEMPTS',
    'attempt_window_seconds' => 'AUTH_LOGIN_ATTEMPT_WINDOW_SECONDS',
    'initial_backoff_seconds' => 'AUTH_LOGIN_INITIAL_BACKOFF_SECONDS',
    'max_backoff_seconds' => 'AUTH_LOGIN_MAX_BACKOFF_SECONDS',
    'lock_after_attempts' => 'AUTH_LOGIN_LOCK_AFTER_ATTEMPTS',
    'lock_enabled' => 'AUTH_LOGIN_LOCK_ENABLED',
    'email_max_attempts' => 'AUTH_LOGIN_EMAIL_MAX_ATTEMPTS',
];

/**
 * Recarrega config/auth.php com as variáveis de proteção do login sob controle
 * do teste, para que o default embarcado no repositório — e não o .env da
 * máquina — seja o que está sob asserção.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, mixed>
 */
function loginThrottleConfig(array $overrides = []): array
{
    $saved = [];

    foreach (LOGIN_THROTTLE_ENV_KEYS as $envKey) {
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

        return $config['login_throttle'] ?? [];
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
function loginThrottleEnvExampleValue(string $envKey): ?string
{
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines as $line) {
        if (str_starts_with(trim($line), "{$envKey}=")) {
            return trim(explode('=', trim($line), 2)[1]);
        }
    }

    return null;
}

// ─── Defaults embarcados ──────────────────────────────────────────────────────

it('parte de cinco tentativas em janela de quinze minutos, com espera de um a quinze minutos', function (): void {
    $config = loginThrottleConfig();

    expect($config['max_attempts'])->toBe(5)
        ->and($config['attempt_window_seconds'])->toBe(900)
        ->and($config['initial_backoff_seconds'])->toBe(60)
        ->and($config['max_backoff_seconds'])->toBe(900);
});

it('parte de cinquenta erros por e-mail, somados entre IPs, para fazer a conta esperar', function (): void {
    expect(loginThrottleConfig()['email_max_attempts'])->toBe(50);
});

it('parte de vinte tentativas para travar a conta', function (): void {
    expect(loginThrottleConfig()['lock_after_attempts'])->toBe(20);
});

it('nasce com o travamento de conta desligado', function (): void {
    expect(loginThrottleConfig()['lock_enabled'])->toBeFalse();
});

it('expõe as chaves de contagem e espera como inteiro', function (string $configKey): void {
    expect(loginThrottleConfig()[$configKey])->toBeInt();
})->with([
    'max_attempts',
    'attempt_window_seconds',
    'initial_backoff_seconds',
    'max_backoff_seconds',
    'lock_after_attempts',
    'email_max_attempts',
]);

it('expõe a chave de travamento como booleano, e não como string', function (): void {
    expect(loginThrottleConfig()['lock_enabled'])->toBeBool();
});

// ─── Coerência entre os limiares ──────────────────────────────────────────────

it('mantém o limiar de travamento acima do limiar de espera', function (): void {
    $config = loginThrottleConfig();

    expect($config['lock_after_attempts'])->toBeGreaterThan($config['max_attempts']);
});

it('mantém o teto por e-mail acima do limiar de espera por e-mail e IP', function (): void {
    $config = loginThrottleConfig();

    expect($config['email_max_attempts'])->toBeGreaterThan($config['max_attempts']);
});

it('mantém o teto da espera igual ou acima da espera inicial', function (): void {
    $config = loginThrottleConfig();

    expect($config['max_backoff_seconds'])->toBeGreaterThanOrEqual($config['initial_backoff_seconds']);
});

// ─── Leitura do ambiente ──────────────────────────────────────────────────────

it('lê cada limiar da variável de ambiente correspondente', function (string $configKey, string $envKey): void {
    expect(loginThrottleConfig([$envKey => '37'])[$configKey])->toBe(37);
})->with([
    'tentativas antes da espera' => ['max_attempts', 'AUTH_LOGIN_MAX_ATTEMPTS'],
    'janela de contagem' => ['attempt_window_seconds', 'AUTH_LOGIN_ATTEMPT_WINDOW_SECONDS'],
    'espera inicial' => ['initial_backoff_seconds', 'AUTH_LOGIN_INITIAL_BACKOFF_SECONDS'],
    'teto da espera' => ['max_backoff_seconds', 'AUTH_LOGIN_MAX_BACKOFF_SECONDS'],
    'tentativas antes do travamento' => ['lock_after_attempts', 'AUTH_LOGIN_LOCK_AFTER_ATTEMPTS'],
    'erros por e-mail antes da espera' => ['email_max_attempts', 'AUTH_LOGIN_EMAIL_MAX_ATTEMPTS'],
]);

it('converte o valor textual do ambiente em booleano estrito no travamento', function (string $envValue, bool $expected): void {
    expect(loginThrottleConfig(['AUTH_LOGIN_LOCK_ENABLED' => $envValue])['lock_enabled'])->toBe($expected);
})->with([
    'desligado por palavra' => ['false', false],
    'desligado por zero' => ['0', false],
    'ligado por palavra' => ['true', true],
    'ligado por um' => ['1', true],
]);

// ─── Documentação no .env.example ─────────────────────────────────────────────

it('documenta no .env.example o mesmo default que a configuração aplica', function (string $configKey, string $envKey): void {
    expect(loginThrottleEnvExampleValue($envKey))->not->toBeNull()
        ->and(loginThrottleConfig([$envKey => loginThrottleEnvExampleValue($envKey)])[$configKey])
        ->toBe(loginThrottleConfig()[$configKey]);
})->with([
    'tentativas antes da espera' => ['max_attempts', 'AUTH_LOGIN_MAX_ATTEMPTS'],
    'janela de contagem' => ['attempt_window_seconds', 'AUTH_LOGIN_ATTEMPT_WINDOW_SECONDS'],
    'espera inicial' => ['initial_backoff_seconds', 'AUTH_LOGIN_INITIAL_BACKOFF_SECONDS'],
    'teto da espera' => ['max_backoff_seconds', 'AUTH_LOGIN_MAX_BACKOFF_SECONDS'],
    'tentativas antes do travamento' => ['lock_after_attempts', 'AUTH_LOGIN_LOCK_AFTER_ATTEMPTS'],
    'travamento habilitado' => ['lock_enabled', 'AUTH_LOGIN_LOCK_ENABLED'],
    'erros por e-mail antes da espera' => ['email_max_attempts', 'AUTH_LOGIN_EMAIL_MAX_ATTEMPTS'],
]);
