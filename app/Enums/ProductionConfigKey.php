<?php

declare(strict_types=1);

namespace App\Enums;

enum ProductionConfigKey: string
{
    case AppKey = 'APP_KEY';

    case AppDebug = 'APP_DEBUG';

    case ClinicalDisk = 'CLINICAL_DISK';

    case DbConnection = 'DB_CONNECTION';

    case QueueConnection = 'QUEUE_CONNECTION';

    case MailMailer = 'MAIL_MAILER';

    case TrustedProxies = 'TRUSTED_PROXIES';

    case TrialFingerprintKey = 'TRIAL_FINGERPRINT_KEY';

    case PassportKeys = 'PASSPORT_PRIVATE_KEY/PASSPORT_PUBLIC_KEY';

    case ReverbCredentials = 'REVERB_APP_KEY/REVERB_APP_SECRET';

    case AbacatePayDevMode = 'ABACATEPAY_DEV_MODE';

    case BillingEnforceModules = 'BILLING_ENFORCE_MODULES';

    public function requirement(): string
    {
        return match ($this) {
            self::AppKey => 'precisa estar preenchida',
            self::AppDebug => 'precisa ser false',
            self::ClinicalDisk => 'precisa apontar para um disco de object storage (driver s3)',
            self::DbConnection => 'precisa ser pgsql',
            self::QueueConnection => 'precisa ser redis',
            self::MailMailer => 'precisa ser resend',
            self::TrustedProxies => 'não pode conter *',
            self::TrialFingerprintKey => 'precisa estar preenchida e ser diferente da APP_KEY',
            self::PassportKeys => 'precisam estar as duas preenchidas',
            self::ReverbCredentials => 'precisam estar as duas preenchidas com BROADCAST_CONNECTION=reverb',
            self::AbacatePayDevMode => 'precisa ficar sem valor ou false em produção',
            self::BillingEnforceModules => 'precisa ficar sem valor ou true em produção',
        };
    }
}
