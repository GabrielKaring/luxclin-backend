<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

const SAFE_PRODUCTION_APP_KEY = 'base64:chave-de-app-marcada-que-nao-pode-vazar=';

const SAFE_PASSPORT_PRIVATE_KEY = '-----BEGIN PRIVATE KEY----- privada-marcada-que-nao-pode-vazar';

const SAFE_PASSPORT_PUBLIC_KEY = '-----BEGIN PUBLIC KEY----- publica-marcada-que-nao-pode-vazar';

const SAFE_REVERB_APP_KEY = 'chave-do-reverb-marcada-que-nao-pode-vazar';

const SAFE_REVERB_APP_SECRET = 'segredo-do-reverb-marcado-que-nao-pode-vazar';

function useSafeProductionConfig(array $overrides = []): void
{
    config(array_merge([
        'app.env' => 'production',
        'database.default' => 'pgsql',
        'app.debug' => false,
        'app.key' => SAFE_PRODUCTION_APP_KEY,
        'clinical.disk' => 'clinical',
        'queue.default' => 'redis',
        'mail.default' => 'resend',
        'app.trusted_proxies' => ['10.0.0.8'],
        'trial.fingerprint_key' => 'chave-de-impressao-marcada-que-nao-pode-vazar',
        'passport.private_key' => SAFE_PASSPORT_PRIVATE_KEY,
        'passport.public_key' => SAFE_PASSPORT_PUBLIC_KEY,
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => SAFE_REVERB_APP_KEY,
        'broadcasting.connections.reverb.secret' => SAFE_REVERB_APP_SECRET,
        'services.abacatepay.dev_mode' => false,
        'billing.enforce_modules' => true,
    ], $overrides));
}

function allUnsafeProductionOverrides(): array
{
    return [
        'database.default' => 'sqlite',
        'app.debug' => true,
        'app.key' => '',
        'clinical.disk' => 'local',
        'queue.default' => 'sync',
        'mail.default' => 'smtp',
        'app.trusted_proxies' => ['*'],
        'trial.fingerprint_key' => '',
        'passport.private_key' => '',
        'passport.public_key' => '',
        'broadcasting.connections.reverb.key' => '',
        'broadcasting.connections.reverb.secret' => '',
        'services.abacatepay.dev_mode' => true,
        'billing.enforce_modules' => false,
    ];
}

it('recusa a subida em produção nomeando a chave insegura sem revelar o valor', function (array $overrides, string $key, string $leakedValue): void {
    useSafeProductionConfig($overrides);

    $exitCode = Artisan::call('deploy:check-config');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and(preg_match_all('/^\s*ERROR\s+'.preg_quote($key, '/').'\b/m', $output))->toBe(1)
        ->and($output)->not->toContain($leakedValue)
        ->and($output)->not->toContain(SAFE_PRODUCTION_APP_KEY);
})->with([
    'DB_CONNECTION sqlite' => [['database.default' => 'sqlite'], 'DB_CONNECTION', 'sqlite'],
    'APP_DEBUG ligado' => [['app.debug' => true], 'APP_DEBUG', 'true'],
    'CLINICAL_DISK no disco local' => [['clinical.disk' => 'local'], 'CLINICAL_DISK', 'local'],
    'CLINICAL_DISK no disco public' => [['clinical.disk' => 'public'], 'CLINICAL_DISK', 'public'],
    'CLINICAL_DISK em disco inexistente' => [['clinical.disk' => 'disco-inexistente-marcado'], 'CLINICAL_DISK', 'disco-inexistente-marcado'],
    'APP_KEY vazia' => [['app.key' => ''], 'APP_KEY', 'base64:'],
    'QUEUE_CONNECTION sync' => [['queue.default' => 'sync'], 'QUEUE_CONNECTION', 'sync'],
    'MAIL_MAILER smtp' => [['mail.default' => 'smtp'], 'MAIL_MAILER', 'smtp'],
    'TRUSTED_PROXIES com curinga na lista' => [['app.trusted_proxies' => ['203.0.113.77', '*']], 'TRUSTED_PROXIES', '203.0.113.77'],
    'TRIAL_FINGERPRINT_KEY vazia' => [['trial.fingerprint_key' => ''], 'TRIAL_FINGERPRINT_KEY', 'chave-de-impressao-marcada'],
    'TRIAL_FINGERPRINT_KEY caindo na APP_KEY' => [['trial.fingerprint_key' => SAFE_PRODUCTION_APP_KEY], 'TRIAL_FINGERPRINT_KEY', 'chave-de-impressao-marcada'],
    'PASSPORT_PRIVATE_KEY vazia' => [['passport.private_key' => ''], 'PASSPORT_PRIVATE_KEY/PASSPORT_PUBLIC_KEY', 'publica-marcada'],
    'PASSPORT_PUBLIC_KEY vazia' => [['passport.public_key' => ''], 'PASSPORT_PRIVATE_KEY/PASSPORT_PUBLIC_KEY', 'privada-marcada'],
    'PASSPORT_PRIVATE_KEY e PASSPORT_PUBLIC_KEY vazias' => [['passport.private_key' => '', 'passport.public_key' => ''], 'PASSPORT_PRIVATE_KEY/PASSPORT_PUBLIC_KEY', 'BEGIN'],
    'REVERB_APP_KEY vazia com BROADCAST_CONNECTION=reverb' => [['broadcasting.connections.reverb.key' => ''], 'REVERB_APP_KEY/REVERB_APP_SECRET', SAFE_REVERB_APP_SECRET],
    'REVERB_APP_SECRET vazio com BROADCAST_CONNECTION=reverb' => [['broadcasting.connections.reverb.secret' => ''], 'REVERB_APP_KEY/REVERB_APP_SECRET', SAFE_REVERB_APP_KEY],
    'ABACATEPAY_DEV_MODE ligado' => [['services.abacatepay.dev_mode' => true], 'ABACATEPAY_DEV_MODE', 'true'],
    'BILLING_ENFORCE_MODULES desligado' => [['billing.enforce_modules' => false], 'BILLING_ENFORCE_MODULES', SAFE_REVERB_APP_SECRET],
]);

it('lista todas as chaves inseguras de uma vez em vez de parar na primeira', function (): void {
    useSafeProductionConfig(allUnsafeProductionOverrides());

    $exitCode = Artisan::call('deploy:check-config');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toMatch('/^\s*ERROR\s+DB_CONNECTION\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+APP_DEBUG\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+APP_KEY\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+CLINICAL_DISK\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+QUEUE_CONNECTION\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+MAIL_MAILER\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+TRUSTED_PROXIES\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+TRIAL_FINGERPRINT_KEY\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+PASSPORT_PRIVATE_KEY\/PASSPORT_PUBLIC_KEY\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+REVERB_APP_KEY\/REVERB_APP_SECRET\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+ABACATEPAY_DEV_MODE\b/m')
        ->and($output)->toMatch('/^\s*ERROR\s+BILLING_ENFORCE_MODULES\b/m');
});

it('deixa subir com a configuração de produção segura e fora de produção mesmo com configuração insegura', function (array $overrides): void {
    useSafeProductionConfig($overrides);

    expect(Artisan::call('deploy:check-config'))->toBe(0);
})->with([
    'produção segura' => [[]],
    'produção com BROADCAST_CONNECTION=log sem credenciais do reverb' => [['broadcasting.default' => 'log', 'broadcasting.connections.reverb.key' => '', 'broadcasting.connections.reverb.secret' => '']],
    'produção com BROADCAST_CONNECTION=null sem credenciais do reverb' => [['broadcasting.default' => 'null', 'broadcasting.connections.reverb.key' => '', 'broadcasting.connections.reverb.secret' => '']],
    'local inseguro' => [array_merge(allUnsafeProductionOverrides(), ['app.env' => 'local'])],
    'testing inseguro' => [array_merge(allUnsafeProductionOverrides(), ['app.env' => 'testing'])],
]);
