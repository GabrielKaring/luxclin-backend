<?php

declare(strict_types=1);

use App\Enums\ProductionConfigKey;
use App\Services\Deploy\ProductionConfigService;

it('não aponta violação alguma fora de produção, mesmo com todas as chaves inseguras', function (): void {
    config([
        'app.env' => 'local',
        'database.default' => 'sqlite',
        'app.debug' => true,
        'app.key' => '',
        'clinical.disk' => 'local',
        'queue.default' => 'sync',
        'mail.default' => 'log',
        'app.trusted_proxies' => ['*'],
        'trial.fingerprint_key' => '',
        'passport.private_key' => '',
        'passport.public_key' => '',
        'services.abacatepay.dev_mode' => true,
        'billing.enforce_modules' => false,
    ]);

    expect(app(ProductionConfigService::class)->violations())->toBe([]);
});

it('aponta em produção só as chaves inseguras, deixando de fora as seguras', function (): void {
    config([
        'app.env' => 'production',
        'database.default' => 'pgsql',
        'app.debug' => false,
        'app.key' => 'base64:chave-de-app',
        'clinical.disk' => 'clinical',
        'queue.default' => 'database',
        'mail.default' => 'resend',
        'app.trusted_proxies' => ['10.0.0.8'],
        'trial.fingerprint_key' => 'base64:chave-de-app',
        'passport.private_key' => '-----BEGIN PRIVATE KEY-----',
        'passport.public_key' => '-----BEGIN PUBLIC KEY-----',
        'services.abacatepay.dev_mode' => false,
        'billing.enforce_modules' => true,
    ]);

    expect(app(ProductionConfigService::class)->violations())
        ->toEqualCanonicalizing([ProductionConfigKey::QueueConnection, ProductionConfigKey::TrialFingerprintKey]);
});

it('aponta DB_CONNECTION em produção quando o banco não é pgsql', function (string $connection): void {
    config([
        'app.env' => 'production',
        'database.default' => $connection,
    ]);

    $violatedKeys = array_map(
        fn (ProductionConfigKey $key): string => $key->value,
        app(ProductionConfigService::class)->violations(),
    );

    expect($violatedKeys)->toContain('DB_CONNECTION');
})->with(['sqlite', 'mysql']);

it('aponta ABACATEPAY_DEV_MODE em produção quando o gateway está no modo de desenvolvimento', function (): void {
    config([
        'app.env' => 'production',
        'services.abacatepay.dev_mode' => true,
    ]);

    $violatedKeys = array_map(
        fn (ProductionConfigKey $key): string => $key->value,
        app(ProductionConfigService::class)->violations(),
    );

    expect($violatedKeys)->toContain('ABACATEPAY_DEV_MODE');
});
