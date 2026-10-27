<?php

declare(strict_types=1);

use App\Enums\ProductionConfigKey;
use Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const PRODUCTION_SECRET_KEYS = [
    'APP_KEY',
    'DB_PASSWORD',
    'REDIS_QUEUE_PASSWORD',
    'R2_ACCESS_KEY_ID',
    'R2_SECRET_ACCESS_KEY',
    'RESEND_API_KEY',
    'RESEND_WEBHOOK_SECRET',
    'TRIAL_FINGERPRINT_KEY',
    'ABACATEPAY_API_KEY',
    'ABACATEPAY_WEBHOOK_SECRET',
    'PASSPORT_PRIVATE_KEY',
    'PASSPORT_PUBLIC_KEY',
    'PASSPORT_PROXY_CLIENT_ID',
    'PASSPORT_PROXY_CLIENT_SECRET',
    'SENTRY_LARAVEL_DSN',
    'ML_FEATURE_STORE_TOKEN',
    'ML_SERVICE_TOKEN',
    'REVERB_APP_KEY',
    'REVERB_APP_SECRET',
];

function productionEnvExample(): array
{
    return Dotenv::parse(file_get_contents(base_path('.env.production.example')));
}

function productionInternalNetwork(): array
{
    return Yaml::parseFile(base_path('docker-compose.prod.yml'))['networks']['internal']['ipam']['config'][0];
}

it('liga a trava de produção e declara cada chave que ela confere', function (): void {
    $example = productionEnvExample();

    $guardedKeys = array_merge(...array_map(
        fn (ProductionConfigKey $key): array => explode('/', $key->value),
        ProductionConfigKey::cases(),
    ));

    expect($example['APP_ENV'] ?? null)->toBe('production')
        ->and(array_values(array_diff($guardedKeys, array_keys($example))))->toBe([]);
});

it('não traz segredo preenchido', function (): void {
    $example = productionEnvExample();

    $missing = array_values(array_diff(PRODUCTION_SECRET_KEYS, array_keys($example)));
    $filled = array_values(array_filter(PRODUCTION_SECRET_KEYS, fn (string $key): bool => ($example[$key] ?? '') !== ''));

    expect($missing)->toBe([])
        ->and($filled)->toBe([]);
});

it('confia como proxy exatamente no ip_range da rede interna, sem curinga e sem o gateway', function (): void {
    $proxies = array_values(array_filter(array_map('trim', explode(',', (string) (productionEnvExample()['TRUSTED_PROXIES'] ?? '')))));
    $network = productionInternalNetwork();

    expect($proxies)->toBe([$network['ip_range']])
        ->and($proxies)->not->toContain($network['subnet'])
        ->and(implode(',', $proxies))->not->toContain('*')
        ->and(IpUtils::checkIp($network['gateway'], $proxies))->toBeFalse();
});

it('passa na trava de produção com os valores do exemplo e só os segredos preenchidos', function (): void {
    $secrets = array_fill_keys(PRODUCTION_SECRET_KEYS, 'segredo-de-teste');
    $secrets['APP_KEY'] = 'base64:'.base64_encode(str_repeat('a', 32));
    $secrets['TRIAL_FINGERPRINT_KEY'] = 'base64:'.base64_encode(str_repeat('b', 32));

    $process = new Process(
        [PHP_BINARY, base_path('artisan'), 'deploy:check-config', '--no-ansi'],
        base_path(),
        array_merge(productionEnvExample(), $secrets, ['APP_CONFIG_CACHE' => sys_get_temp_dir().'/sem-cache-de-config.php']),
    );
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
});
