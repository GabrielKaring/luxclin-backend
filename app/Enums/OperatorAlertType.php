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

    public function title(): string
    {
        return match ($this) {
            self::TrialClinicRetained => 'Clínica com teste vencido retida sem destinatário para o aviso de eliminação',
            self::PaymentWebhookNotConfigured => 'Webhook do gateway de pagamento recusado: segredo não configurado',
            self::PaymentWebhookRefused => 'Webhook do gateway de pagamento recusado em sequência: segredo ou assinatura inválidos',
            self::PaymentRejected => 'Pagamento que o gateway não confirma como esperado (valor, produto ou cliente divergente)',
            self::UnexpectedSubscription => 'Assinatura inesperada no gateway: cancelamento pedido, conferir reembolso manual',
            self::UnmatchedPayment => 'Pagamento no gateway sem checkout nem clínica correspondente',
        };
    }

    public function throttleMinutes(): int
    {
        return match ($this) {
            self::TrialClinicRetained => 20 * 60,
            self::PaymentWebhookNotConfigured, self::PaymentWebhookRefused => 60,
            self::PaymentRejected, self::UnexpectedSubscription, self::UnmatchedPayment => 24 * 60,
        };
    }
}
