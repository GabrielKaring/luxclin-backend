<?php

declare(strict_types=1);

namespace App\Enums;

enum OperatorAlertType: string
{
    case TrialClinicRetained = 'trial_clinic_retained';

    case PaymentWebhookNotConfigured = 'payment_webhook_not_configured';

    case PaymentWebhookRefused = 'payment_webhook_refused';

    case PaymentRejected = 'payment_rejected';

    case UnexpectedSubscription = 'unexpected_subscription';

    case UnmatchedPayment = 'unmatched_payment';

    case UnexpectedRenewal = 'unexpected_renewal';

    case PaymentReversed = 'payment_reversed';

    case SubscriptionDiverged = 'subscription_diverged';

    case UpgradeChargeUnapplied = 'upgrade_charge_unapplied';

    case GatewayPlanChangeFailed = 'gateway_plan_change_failed';

    public function title(): string
    {
        return match ($this) {
            self::TrialClinicRetained => 'Clínica com teste vencido retida sem destinatário para o aviso de eliminação',
            self::PaymentWebhookNotConfigured => 'Webhook do gateway de pagamento recusado: segredo não configurado',
            self::PaymentWebhookRefused => 'Webhook do gateway de pagamento recusado em sequência: segredo ou assinatura inválidos',
            self::PaymentRejected => 'Pagamento que o gateway não confirma como esperado (valor, produto ou cliente divergente)',
            self::UnexpectedSubscription => 'Assinatura inesperada no gateway: cancelamento pedido, conferir reembolso manual',
            self::UnmatchedPayment => 'Pagamento no gateway sem checkout nem clínica correspondente',
            self::UnexpectedRenewal => 'Renovação cobrada de assinatura cancelada ou substituída: conferir o reembolso manual',
            self::PaymentReversed => 'Reembolso ou contestação no gateway: registrar com billing:refund ou billing:chargeback',
            self::SubscriptionDiverged => 'Assinatura no gateway diverge da local (cliente, valor ou cancelamento)',
            self::UpgradeChargeUnapplied => 'Cobrança avulsa de upgrade paga e não aplicada: conferir o reembolso',
            self::GatewayPlanChangeFailed => 'Troca de plano não registrada no gateway: a próxima renovação seria cobrada pelo plano anterior',
        };
    }

    public function throttleMinutes(): int
    {
        return match ($this) {
            self::TrialClinicRetained => 20 * 60,
            self::PaymentWebhookNotConfigured, self::PaymentWebhookRefused => 60,
            self::PaymentRejected,
            self::UnexpectedSubscription,
            self::UnmatchedPayment,
            self::UnexpectedRenewal,
            self::PaymentReversed,
            self::SubscriptionDiverged,
            self::UpgradeChargeUnapplied,
            self::GatewayPlanChangeFailed => 24 * 60,
        };
    }
}
