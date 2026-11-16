<?php

declare(strict_types=1);

namespace App\Services\Deploy;

use App\Enums\ProductionConfigKey;
use Illuminate\Contracts\Config\Repository as Config;

class ProductionConfigService
{
    public function __construct(
        private readonly Config $config,
    ) {}

    /**
     * @return list<ProductionConfigKey>
     */
    public function violations(): array
    {
        if ($this->config->get('app.env') !== 'production') {
            return [];
        }

        return array_values(array_filter(
            ProductionConfigKey::cases(),
            fn (ProductionConfigKey $key): bool => $this->isUnsafe($key),
        ));
    }

    private function isUnsafe(ProductionConfigKey $key): bool
    {
        return match ($key) {
            ProductionConfigKey::AppKey => blank($this->config->get('app.key')),
            ProductionConfigKey::AppDebug => (bool) $this->config->get('app.debug'),
            ProductionConfigKey::ClinicalDisk => $this->clinicalDiskDriver() !== 's3',
            ProductionConfigKey::DbConnection => $this->config->get('database.default') !== 'pgsql',
            ProductionConfigKey::QueueConnection => $this->config->get('queue.default') !== 'redis',
            ProductionConfigKey::MailMailer => $this->config->get('mail.default') !== 'resend',
            ProductionConfigKey::TrustedProxies => $this->trustsAnyProxy(),
            ProductionConfigKey::TrialFingerprintKey => $this->fingerprintKeyFallsBackToAppKey(),
            ProductionConfigKey::PassportKeys => blank($this->config->get('passport.private_key'))
                || blank($this->config->get('passport.public_key')),
            ProductionConfigKey::ReverbCredentials => $this->reverbCredentialsMissing(),
            ProductionConfigKey::AbacatePayDevMode => $this->config->get('services.abacatepay.dev_mode') === true,
            ProductionConfigKey::BillingEnforceModules => $this->config->get('billing.enforce_modules') !== true,
        };
    }

    private function clinicalDiskDriver(): mixed
    {
        $disk = (string) $this->config->get('clinical.disk');

        return $this->config->get("filesystems.disks.{$disk}.driver");
    }

    private function trustsAnyProxy(): bool
    {
        foreach ((array) $this->config->get('app.trusted_proxies') as $proxy) {
            if (str_contains((string) $proxy, '*')) {
                return true;
            }
        }

        return false;
    }

    private function reverbCredentialsMissing(): bool
    {
        if ($this->config->get('broadcasting.default') !== 'reverb') {
            return false;
        }

        return blank($this->config->get('broadcasting.connections.reverb.key'))
            || blank($this->config->get('broadcasting.connections.reverb.secret'));
    }

    private function fingerprintKeyFallsBackToAppKey(): bool
    {
        $fingerprintKey = $this->config->get('trial.fingerprint_key');

        return blank($fingerprintKey) || $fingerprintKey === $this->config->get('app.key');
    }
}
